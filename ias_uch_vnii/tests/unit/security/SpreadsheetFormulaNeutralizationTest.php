<?php

namespace tests\unit\security;

use app\components\InventoryService;
use app\controllers\ArmController;
use app\controllers\AuditController;
use app\controllers\TasksController;
use Codeception\Test\Unit;
use ReflectionClass;
use ReflectionMethod;

/**
 * Тесты защиты от Excel/CSV Formula Injection (DDE / CSV Injection)
 * во всех экспортерах системы: AuditController, ArmController, InventoryService, TasksController.
 */
class SpreadsheetFormulaNeutralizationTest extends Unit
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function dangerousFormulaPayloadsProvider(): array
    {
        return [
            'cmd_dde_equals' => ["=CMD|' /C calc'!A0"],
            'plus_formula' => ['+1+1'],
            'minus_formula' => ['-2+3'],
            'at_sum_formula' => ['@SUM(1+1)'],
            'tab_prefixed_formula' => ["\t=1+1"],
            'cr_prefixed_formula' => ["\r=1+1"],
            'space_prefixed_hyperlink' => ['  =HYPERLINK("http://evil")'],
            'space_prefixed_plus' => ['  +CMD|calc'],
            'space_prefixed_minus' => ['  -2+3'],
            'space_prefixed_at' => ['  @SUM(A1:A10)'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function safeStringsProvider(): array
    {
        return [
            'cyrillic_name' => ['Системный блок'],
            'mc04_inventory' => ['МЦ.04-001'],
            'digits_only' => ['12345'],
            'empty_string' => [''],
            'asset_code_with_hyphen' => ['UTS-000001'],
            'email_with_at_in_middle' => ['ivanov@vniicentr.ru'],
            'text_with_plus_in_middle' => ['HP LaserJet + Duplex'],
            'text_with_equals_in_middle' => ['Параметр A=B'],
        ];
    }

    private function invokePrivateInstanceMethod(string $className, string $methodName, $value): string
    {
        $refClass = new ReflectionClass($className);
        $instance = $refClass->newInstanceWithoutConstructor();
        $method = $refClass->getMethod($methodName);
        $method->setAccessible(true);

        return (string) $method->invoke($instance, $value);
    }

    private function invokePrivateStaticMethod(string $className, string $methodName, $value): string
    {
        $method = new ReflectionMethod($className, $methodName);
        $method->setAccessible(true);

        return (string) $method->invoke(null, $value);
    }

    /**
     * @dataProvider dangerousFormulaPayloadsProvider
     */
    public function testAuditControllerNeutralizesDangerousPayloads(string $payload): void
    {
        $result = $this->invokePrivateInstanceMethod(
            AuditController::class,
            'neutralizeSpreadsheetValue',
            $payload
        );

        $this->assertSame("'" . $payload, $result);
    }

    /**
     * @dataProvider dangerousFormulaPayloadsProvider
     */
    public function testArmControllerNeutralizesDangerousPayloads(string $payload): void
    {
        $result = $this->invokePrivateInstanceMethod(
            ArmController::class,
            'neutralizeSpreadsheetValue',
            $payload
        );

        $this->assertSame("'" . $payload, $result);
    }

    /**
     * @dataProvider dangerousFormulaPayloadsProvider
     */
    public function testInventoryServiceNeutralizesDangerousPayloads(string $payload): void
    {
        $result = $this->invokePrivateStaticMethod(
            InventoryService::class,
            'neutralizeSpreadsheetValue',
            $payload
        );

        $this->assertSame("'" . $payload, $result);
    }

    /**
     * @dataProvider safeStringsProvider
     */
    public function testSafeStringsAreNotMangledAcrossAllNeutralizers(string $safeValue): void
    {
        $this->assertSame(
            $safeValue,
            $this->invokePrivateInstanceMethod(AuditController::class, 'neutralizeSpreadsheetValue', $safeValue),
            'AuditController не должен искажать безопасную строку.'
        );

        $this->assertSame(
            $safeValue,
            $this->invokePrivateInstanceMethod(ArmController::class, 'neutralizeSpreadsheetValue', $safeValue),
            'ArmController не должен искажать безопасную строку.'
        );

        $this->assertSame(
            $safeValue,
            $this->invokePrivateStaticMethod(InventoryService::class, 'neutralizeSpreadsheetValue', $safeValue),
            'InventoryService не должен искажать безопасную строку.'
        );

        $this->assertSame(
            $safeValue,
            $this->invokePrivateInstanceMethod(TasksController::class, 'sanitizeSpreadsheetCell', $safeValue),
            'TasksController не должен искажать безопасную строку.'
        );
    }

    public function testNullAndControlPrefixEdgeCases(): void
    {
        $this->assertSame(
            '',
            $this->invokePrivateInstanceMethod(AuditController::class, 'neutralizeSpreadsheetValue', null)
        );
        $this->assertSame(
            '',
            $this->invokePrivateInstanceMethod(ArmController::class, 'neutralizeSpreadsheetValue', null)
        );
        $this->assertSame(
            '',
            $this->invokePrivateStaticMethod(InventoryService::class, 'neutralizeSpreadsheetValue', null)
        );

        // Ведущие управляющие символы TAB/CR также нейтрализуются в AuditController, ArmController и TasksController
        foreach (["\tplain", "\rplain"] as $ctrlPayload) {
            $this->assertSame(
                "'" . $ctrlPayload,
                $this->invokePrivateInstanceMethod(AuditController::class, 'neutralizeSpreadsheetValue', $ctrlPayload)
            );
            $this->assertSame(
                "'" . $ctrlPayload,
                $this->invokePrivateInstanceMethod(ArmController::class, 'neutralizeSpreadsheetValue', $ctrlPayload)
            );
            $this->assertSame(
                "'" . $ctrlPayload,
                $this->invokePrivateInstanceMethod(TasksController::class, 'sanitizeSpreadsheetCell', $ctrlPayload)
            );
        }

        // TasksController также нейтрализует базовые триггеры =, +, -, @
        foreach (["=CMD|' /C calc'!A0", '+1+1', '-2+3', '@SUM(1+1)'] as $basicPayload) {
            $this->assertSame(
                "'" . $basicPayload,
                $this->invokePrivateInstanceMethod(TasksController::class, 'sanitizeSpreadsheetCell', $basicPayload)
            );
        }
    }
}
