<?php

namespace app\components;

use app\models\entities\Equipment;
use app\models\entities\InventoryCampaign;
use app\models\entities\InventoryItem;
use app\models\entities\Location;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Сервис проведения кампаний инвентаризации, сканирования кодов и формирования акта расхождений.
 */
class InventoryService
{
    private const ALLOWED_SCAN_METHODS = ['hid', 'manual', 'camera'];

    /**
     * Создаёт кампанию инвентаризации в транзакции и наполняет inventory_items снимком активных ТС.
     *
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public static function createCampaign(array $data, int $userId): InventoryCampaign
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('Укажите наименование кампании инвентаризации.');
        }

        $scopeType = trim((string) ($data['scope_type'] ?? InventoryCampaign::SCOPE_ALL));
        if (!in_array($scopeType, [InventoryCampaign::SCOPE_ALL, InventoryCampaign::SCOPE_LOCATION], true)) {
            throw new \InvalidArgumentException('Некорректная область охвата инвентаризации.');
        }

        $scopeLocationId = null;
        if ($scopeType === InventoryCampaign::SCOPE_LOCATION) {
            $scopeLocationId = isset($data['scope_location_id']) ? (int) $data['scope_location_id'] : 0;
            if ($scopeLocationId <= 0 || !Location::find()->where(['id' => $scopeLocationId])->exists()) {
                throw new \InvalidArgumentException('Для инвентаризации по помещению выберите корректное помещение.');
            }
        }

        $status = trim((string) ($data['status'] ?? InventoryCampaign::STATUS_ACTIVE));
        if (!in_array($status, [InventoryCampaign::STATUS_DRAFT, InventoryCampaign::STATUS_ACTIVE], true)) {
            $status = InventoryCampaign::STATUS_ACTIVE;
        }

        $orderNumber = trim((string) ($data['order_number'] ?? ''));
        $orderDate = trim((string) ($data['order_date'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));
        $requestedCode = trim((string) ($data['code'] ?? ''));

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();

        try {
            $code = $requestedCode !== '' ? $requestedCode : self::generateNextCampaignCode();

            $campaign = new InventoryCampaign();
            $campaign->code = $code;
            $campaign->title = $title;
            $campaign->scope_type = $scopeType;
            $campaign->scope_location_id = $scopeLocationId;
            $campaign->order_number = $orderNumber !== '' ? $orderNumber : null;
            $campaign->order_date = $orderDate !== '' ? $orderDate : null;
            $campaign->status = $status;
            $campaign->notes = $notes !== '' ? $notes : null;
            $campaign->created_by = $userId > 0 ? $userId : null;

            if (!$campaign->save()) {
                $errors = $campaign->getFirstErrors();
                $firstError = reset($errors) ?: 'Не удалось сохранить кампанию инвентаризации.';
                throw new \RuntimeException((string) $firstError);
            }

            $params = [
                ':campaign_id' => (int) $campaign->id,
                ':status_pending' => InventoryItem::STATUS_PENDING,
            ];
            $whereLocation = '';
            if ($scopeType === InventoryCampaign::SCOPE_LOCATION && $scopeLocationId !== null) {
                $whereLocation = ' AND e.location_id = :scope_location_id';
                $params[':scope_location_id'] = $scopeLocationId;
            }

            $insertedCount = (int) $db->createCommand(
                'INSERT INTO tech_accounting.inventory_items (
                    campaign_id,
                    equipment_id,
                    expected_location_id,
                    expected_user_id,
                    reconciliation_status
                )
                SELECT
                    :campaign_id,
                    e.id,
                    e.location_id,
                    e.responsible_user_id,
                    :status_pending
                FROM tech_accounting.equipment e
                WHERE e.is_deleted = false
                  AND e.is_archived = false' . $whereLocation . '
                ORDER BY e.id ASC',
                $params
            )->execute();

            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            throw $e;
        }

        AuditLog::log('inventory.create', 'inventory_campaign', (int) $campaign->id, 'success', [
            'code' => $campaign->code,
            'title' => $campaign->title,
            'scope_type' => $campaign->scope_type,
            'scope_location_id' => $campaign->scope_location_id,
            'items_count' => $insertedCount,
            'created_by' => $userId,
        ]);

        return $campaign;
    }

    /**
     * Сводная статистика по одной кампании инвентаризации.
     *
     * @return array{total: int, pending: int, matched: int, moved_location: int, moved_user: int, shortage: int, surplus: int, faulty: int, checked: int}
     */
    public static function getCampaignStats(int $campaignId): array
    {
        if ($campaignId <= 0) {
            return self::emptyStats();
        }

        $batch = self::getCampaignStatsBatch([$campaignId]);

        return $batch[$campaignId] ?? self::emptyStats();
    }

    /**
     * Пакетная статистика по списку кампаний (1 SQL-запрос с GROUP BY).
     *
     * @param int[] $campaignIds
     * @return array<int, array{total: int, pending: int, matched: int, moved_location: int, moved_user: int, shortage: int, surplus: int, faulty: int, checked: int}>
     */
    public static function getCampaignStatsBatch(array $campaignIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $campaignIds),
            static fn(int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        $result = [];
        foreach ($ids as $id) {
            $result[$id] = self::emptyStats();
        }

        $rows = (new Query())
            ->select([
                'campaign_id',
                'reconciliation_status',
                'cnt' => new Expression('COUNT(*)'),
            ])
            ->from(InventoryItem::tableName())
            ->where(['campaign_id' => $ids])
            ->groupBy(['campaign_id', 'reconciliation_status'])
            ->all();

        foreach ($rows as $row) {
            $cid = (int) ($row['campaign_id'] ?? 0);
            $status = (string) ($row['reconciliation_status'] ?? '');
            $cnt = (int) ($row['cnt'] ?? 0);
            if (!isset($result[$cid])) {
                continue;
            }
            if (array_key_exists($status, $result[$cid])) {
                $result[$cid][$status] = $cnt;
            }
            $result[$cid]['total'] += $cnt;
        }

        foreach ($result as $cid => $stat) {
            $result[$cid]['checked'] = max(0, $stat['total'] - $stat['pending']);
        }

        return $result;
    }

    /**
     * Обработка сканирования штрихкода / инвентарного / серийного номера в активной кампании.
     *
     * @return array<string, mixed>
     */
    public static function scanCode(
        int $campaignId,
        string $code,
        ?int $actualLocationId,
        int $userId,
        string $scanMethod = 'hid',
        ?string $note = null
    ): array {
        $code = trim($code);
        if ($code === '') {
            return [
                'success' => false,
                'status' => null,
                'message' => 'Отсканирован пустой код.',
                'item' => null,
                'stats' => self::getCampaignStats($campaignId),
            ];
        }

        if (mb_strlen($code, 'UTF-8') > 64) {
            $code = mb_substr($code, 0, 64, 'UTF-8');
        }

        $actualLocationId = ($actualLocationId !== null && $actualLocationId > 0) ? $actualLocationId : null;
        $scanMethod = in_array($scanMethod, self::ALLOWED_SCAN_METHODS, true) ? $scanMethod : 'hid';
        $note = $note !== null ? trim($note) : null;
        if ($note === '') {
            $note = null;
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();

        try {
            /** @var InventoryCampaign|null $campaign */
            $campaign = InventoryCampaign::findBySql(
                'SELECT * FROM tech_accounting.inventory_campaigns WHERE id = :id FOR UPDATE',
                [':id' => $campaignId]
            )->one();

            if ($campaign === null) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'status' => null,
                    'message' => 'Кампания инвентаризации не найдена.',
                    'item' => null,
                    'stats' => self::emptyStats(),
                ];
            }

            if ($campaign->status !== InventoryCampaign::STATUS_ACTIVE) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'status' => null,
                    'message' => 'Кампания не в статусе «В работе» — сканирование недоступно.',
                    'item' => null,
                    'stats' => self::getCampaignStats($campaignId),
                ];
            }

            $actualLocation = null;
            if ($actualLocationId !== null) {
                $actualLocation = Location::findOne($actualLocationId);
                if ($actualLocation === null) {
                    $transaction->rollBack();
                    return [
                        'success' => false,
                        'status' => null,
                        'message' => 'Выбранное фактическое помещение не найдено в справочнике.',
                        'item' => null,
                        'stats' => self::getCampaignStats($campaignId),
                    ];
                }
            }

            $equipment = self::findEquipmentByCode($code);

            if ($equipment !== null) {
                /** @var InventoryItem|null $item */
                $item = InventoryItem::findBySql(
                    'SELECT * FROM tech_accounting.inventory_items
                     WHERE campaign_id = :cid AND equipment_id = :eid
                     FOR UPDATE',
                    [':cid' => $campaignId, ':eid' => (int) $equipment->id]
                )->one();

                $wasInSnapshot = $item !== null;
                if ($item === null) {
                    $item = new InventoryItem();
                    $item->campaign_id = $campaignId;
                    $item->equipment_id = (int) $equipment->id;
                    $item->expected_location_id = $equipment->location_id !== null ? (int) $equipment->location_id : null;
                    $item->expected_user_id = $equipment->responsible_user_id !== null ? (int) $equipment->responsible_user_id : null;
                }

                $expectedLocationId = $item->expected_location_id !== null
                    ? (int) $item->expected_location_id
                    : ($equipment->location_id !== null ? (int) $equipment->location_id : null);

                $effectiveActualLocationId = $actualLocationId;
                if (
                    $effectiveActualLocationId === null
                    && !$wasInSnapshot
                    && $campaign->scope_type === InventoryCampaign::SCOPE_LOCATION
                    && $campaign->scope_location_id !== null
                ) {
                    $effectiveActualLocationId = (int) $campaign->scope_location_id;
                }

                if ($effectiveActualLocationId === null || ($expectedLocationId !== null && $effectiveActualLocationId === $expectedLocationId)) {
                    $item->reconciliation_status = InventoryItem::STATUS_MATCHED;
                    $item->actual_location_id = $effectiveActualLocationId ?? $expectedLocationId;
                } else {
                    $item->reconciliation_status = InventoryItem::STATUS_MOVED_LOCATION;
                    $item->actual_location_id = $effectiveActualLocationId;
                }

                $item->scanned_code = $code;
                $item->scan_method = $scanMethod;
                $item->scanned_by = $userId > 0 ? $userId : null;
                $item->scanned_at = new Expression('NOW()');
                if ($note !== null) {
                    $item->note = $note;
                }

                if (!$item->save(false)) {
                    throw new \RuntimeException('Не удалось сохранить результат сверки позиции.');
                }

                $assetLabel = trim((string) ($equipment->asset_code ?: $equipment->inventory_number ?: ('#' . $equipment->id)));
                if ($item->reconciliation_status === InventoryItem::STATUS_MATCHED) {
                    $message = sprintf('Подтверждено: %s (%s)', $equipment->name, $assetLabel);
                } else {
                    $expectedLoc = $item->expectedLocation ? $item->expectedLocation->name : 'не указано';
                    $actualLocName = $actualLocation ? $actualLocation->name : ($item->actualLocation ? $item->actualLocation->name : 'не указано');
                    $message = sprintf(
                        'Перемещение: %s (%s) — числится в «%s», фактически в «%s»',
                        $equipment->name,
                        $assetLabel,
                        $expectedLoc,
                        $actualLocName
                    );
                }
            } else {
                /** @var InventoryItem|null $item */
                $item = InventoryItem::findBySql(
                    'SELECT * FROM tech_accounting.inventory_items
                     WHERE campaign_id = :cid
                       AND equipment_id IS NULL
                       AND UPPER(scanned_code) = UPPER(:code)
                     ORDER BY id ASC
                     LIMIT 1
                     FOR UPDATE',
                    [':cid' => $campaignId, ':code' => $code]
                )->one();

                $isExistingSurplus = $item !== null;
                if ($item === null) {
                    $item = new InventoryItem();
                    $item->campaign_id = $campaignId;
                    $item->equipment_id = null;
                    $item->scanned_code = $code;
                }

                $item->actual_location_id = $actualLocationId;
                $item->reconciliation_status = InventoryItem::STATUS_SURPLUS;
                $item->scan_method = $scanMethod;
                $item->scanned_by = $userId > 0 ? $userId : null;
                $item->scanned_at = new Expression('NOW()');
                if ($note !== null) {
                    $item->note = $note;
                }

                if (!$item->save(false)) {
                    throw new \RuntimeException('Не удалось зафиксировать излишек.');
                }

                $message = $isExistingSurplus
                    ? sprintf('Излишек (повторное сканирование, не найдено в учёте): %s', $code)
                    : sprintf('Излишек (не найдено в учёте): %s', $code);
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            Yii::error('InventoryService::scanCode failed: ' . $e->getMessage(), __METHOD__);
            return [
                'success' => false,
                'status' => null,
                'message' => 'Ошибка обработки сканирования: ' . $e->getMessage(),
                'item' => null,
                'stats' => self::getCampaignStats($campaignId),
            ];
        }

        $freshItem = InventoryItem::find()
            ->with(['equipment', 'expectedLocation', 'actualLocation', 'expectedUser', 'scannedByUser'])
            ->where(['id' => $item->id])
            ->one();

        $statusLabels = InventoryItem::statusLabels();
        $resultStatus = $freshItem ? $freshItem->reconciliation_status : $item->reconciliation_status;

        return [
            'success' => true,
            'status' => $resultStatus,
            'status_label' => $statusLabels[$resultStatus] ?? $resultStatus,
            'message' => $message,
            'item' => $freshItem ? self::serializeItem($freshItem) : null,
            'stats' => self::getCampaignStats($campaignId),
        ];
    }

    /**
     * Ручное изменение статуса позиции инвентаризации.
     *
     * @return array<string, mixed>
     */
    public static function updateItemStatus(
        int $campaignId,
        int $itemId,
        string $status,
        int $userId,
        ?int $actualLocationId = null,
        ?string $note = null
    ): array {
        $statusLabels = InventoryItem::statusLabels();
        if (!isset($statusLabels[$status])) {
            return [
                'success' => false,
                'status' => null,
                'message' => 'Недопустимый статус сверки.',
                'item' => null,
                'stats' => self::getCampaignStats($campaignId),
            ];
        }

        $actualLocationId = ($actualLocationId !== null && $actualLocationId > 0) ? $actualLocationId : null;

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();

        try {
            /** @var InventoryCampaign|null $campaign */
            $campaign = InventoryCampaign::findBySql(
                'SELECT * FROM tech_accounting.inventory_campaigns WHERE id = :id FOR UPDATE',
                [':id' => $campaignId]
            )->one();

            if ($campaign === null) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'status' => null,
                    'message' => 'Кампания инвентаризации не найдена.',
                    'item' => null,
                    'stats' => self::emptyStats(),
                ];
            }

            if ($campaign->status !== InventoryCampaign::STATUS_ACTIVE) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'status' => null,
                    'message' => 'Изменение позиций недоступно для завершённой или неактивной кампании.',
                    'item' => null,
                    'stats' => self::getCampaignStats($campaignId),
                ];
            }

            /** @var InventoryItem|null $item */
            $item = InventoryItem::findBySql(
                'SELECT * FROM tech_accounting.inventory_items
                 WHERE id = :id AND campaign_id = :cid
                 FOR UPDATE',
                [':id' => $itemId, ':cid' => $campaignId]
            )->one();

            if ($item === null) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'status' => null,
                    'message' => 'Позиция инвентаризации не найдена.',
                    'item' => null,
                    'stats' => self::getCampaignStats($campaignId),
                ];
            }

            if ($actualLocationId !== null && !Location::find()->where(['id' => $actualLocationId])->exists()) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'status' => null,
                    'message' => 'Указанное помещение не найдено в справочнике.',
                    'item' => null,
                    'stats' => self::getCampaignStats($campaignId),
                ];
            }

            $item->reconciliation_status = $status;

            if ($status === InventoryItem::STATUS_PENDING) {
                $item->actual_location_id = null;
                $item->scan_method = null;
                $item->scanned_by = null;
                $item->scanned_at = null;
            } else {
                if ($actualLocationId !== null) {
                    $item->actual_location_id = $actualLocationId;
                } elseif ($status === InventoryItem::STATUS_MATCHED && $item->actual_location_id === null) {
                    $item->actual_location_id = $item->expected_location_id;
                }
                $item->scan_method = 'manual';
                $item->scanned_by = $userId > 0 ? $userId : null;
                $item->scanned_at = new Expression('NOW()');
            }

            if ($note !== null) {
                $trimmedNote = trim($note);
                $item->note = $trimmedNote !== '' ? $trimmedNote : null;
            }

            if (!$item->save(false)) {
                throw new \RuntimeException('Не удалось обновить статус позиции.');
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            Yii::error('InventoryService::updateItemStatus failed: ' . $e->getMessage(), __METHOD__);
            return [
                'success' => false,
                'status' => null,
                'message' => 'Ошибка обновления позиции: ' . $e->getMessage(),
                'item' => null,
                'stats' => self::getCampaignStats($campaignId),
            ];
        }

        $freshItem = InventoryItem::find()
            ->with(['equipment', 'expectedLocation', 'actualLocation', 'expectedUser', 'scannedByUser'])
            ->where(['id' => $item->id])
            ->one();

        return [
            'success' => true,
            'status' => $status,
            'status_label' => $statusLabels[$status] ?? $status,
            'message' => 'Статус позиции обновлён: ' . ($statusLabels[$status] ?? $status) . '.',
            'item' => $freshItem ? self::serializeItem($freshItem) : null,
            'stats' => self::getCampaignStats($campaignId),
        ];
    }

    /**
     * Завершает кампанию инвентаризации: все оставшиеся pending переводит в shortage,
     * выставляет статус closed и closed_at = NOW(), пишет AuditLog.
     *
     * @return array<string, mixed>
     */
    public static function closeCampaign(int $campaignId, int $userId): array
    {
        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();

        try {
            /** @var InventoryCampaign|null $campaign */
            $campaign = InventoryCampaign::findBySql(
                'SELECT * FROM tech_accounting.inventory_campaigns WHERE id = :id FOR UPDATE',
                [':id' => $campaignId]
            )->one();

            if ($campaign === null) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'message' => 'Кампания инвентаризации не найдена.',
                    'auto_shortage' => 0,
                    'stats' => self::emptyStats(),
                ];
            }

            if ($campaign->status === InventoryCampaign::STATUS_CLOSED) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'message' => 'Кампания уже завершена.',
                    'auto_shortage' => 0,
                    'stats' => self::getCampaignStats($campaignId),
                ];
            }

            if ($campaign->status === InventoryCampaign::STATUS_CANCELLED) {
                $transaction->rollBack();
                return [
                    'success' => false,
                    'message' => 'Нельзя завершить отменённую кампанию.',
                    'auto_shortage' => 0,
                    'stats' => self::getCampaignStats($campaignId),
                ];
            }

            // Блокируем все непроверенные позиции и переводим их в недостачу.
            $db->createCommand(
                'SELECT id FROM tech_accounting.inventory_items
                 WHERE campaign_id = :cid AND reconciliation_status = :pending
                 FOR UPDATE',
                [
                    ':cid' => $campaignId,
                    ':pending' => InventoryItem::STATUS_PENDING,
                ]
            )->queryColumn();

            $shortageCount = (int) $db->createCommand(
                'UPDATE tech_accounting.inventory_items
                 SET reconciliation_status = :shortage
                 WHERE campaign_id = :cid AND reconciliation_status = :pending',
                [
                    ':shortage' => InventoryItem::STATUS_SHORTAGE,
                    ':cid' => $campaignId,
                    ':pending' => InventoryItem::STATUS_PENDING,
                ]
            )->execute();

            $campaign->status = InventoryCampaign::STATUS_CLOSED;
            $campaign->closed_at = new Expression('NOW()');
            $campaign->save(false, ['status', 'closed_at']);

            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            Yii::error('InventoryService::closeCampaign failed: ' . $e->getMessage(), __METHOD__);
            return [
                'success' => false,
                'message' => 'Ошибка завершения кампании: ' . $e->getMessage(),
                'auto_shortage' => 0,
                'stats' => self::getCampaignStats($campaignId),
            ];
        }

        $stats = self::getCampaignStats($campaignId);

        AuditLog::log('inventory.close', 'inventory_campaign', (int) $campaignId, 'success', [
            'code' => $campaign->code,
            'auto_shortage' => $shortageCount,
            'stats' => $stats,
            'closed_by' => $userId,
        ]);

        return [
            'success' => true,
            'message' => sprintf(
                'Инвентаризация %s завершена. Автоматически переведено в недостачу: %d.',
                $campaign->code,
                $shortageCount
            ),
            'auto_shortage' => $shortageCount,
            'stats' => $stats,
        ];
    }

    /**
     * Формирует XLSX-файл акта расхождений и полной ведомости инвентаризации во временной директории.
     * Вызывающий контроллер обязан удалить файл после отправки (Response::EVENT_AFTER_SEND).
     *
     * @throws \RuntimeException
     */
    public static function exportDiscrepancyXlsx(InventoryCampaign $campaign): string
    {
        $items = InventoryItem::find()
            ->with(['equipment', 'expectedLocation', 'actualLocation', 'expectedUser', 'scannedByUser'])
            ->where(['campaign_id' => $campaign->id])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        $stats = self::getCampaignStats((int) $campaign->id);
        $statusLabels = InventoryItem::statusLabels();
        $categoryLabels = Equipment::accountingCategoryLabels();

        $discrepancies = array_values(array_filter(
            $items,
            static fn(InventoryItem $item): bool => $item->reconciliation_status !== InventoryItem::STATUS_MATCHED
        ));

        $spreadsheet = new Spreadsheet();

        // Лист 1: Сводка и расхождения
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Расхождения');

        $metaRows = [
            ['Акт расхождений по результатам инвентаризации ТС', ''],
            ['Код кампании', $campaign->code],
            ['Наименование', $campaign->title],
            ['Область охвата', $campaign->scope_type === InventoryCampaign::SCOPE_LOCATION && $campaign->scopeLocation
                ? $campaign->scopeLocation->getDisplayLabel()
                : $campaign->getScopeLabel()],
            ['Приказ № / дата', trim(($campaign->order_number ?: '—') . ($campaign->order_date ? ' от ' . $campaign->order_date : ''))],
            ['Статус кампании', $campaign->getStatusLabel()],
            ['Дата создания', (string) $campaign->created_at],
            ['Дата завершения', (string) ($campaign->closed_at ?: '—')],
            ['Итого позиций / Проверено', $stats['total'] . ' / ' . $stats['checked']],
            ['Совпадает / Перемещено / Неисправно', $stats['matched'] . ' / ' . $stats['moved_location'] . ' / ' . $stats['faulty']],
            ['Недостача / Излишки / Не проверено', $stats['shortage'] . ' / ' . $stats['surplus'] . ' / ' . $stats['pending']],
        ];

        $rowNum = 1;
        foreach ($metaRows as $idx => $pair) {
            $sheet->setCellValueExplicit([1, $rowNum], self::neutralizeSpreadsheetValue($pair[0]), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $rowNum], self::neutralizeSpreadsheetValue($pair[1]), DataType::TYPE_STRING);
            if ($idx === 0) {
                $sheet->getStyle('A1:B1')->getFont()->setBold(true)->setSize(13);
            } else {
                $sheet->getStyle('A' . $rowNum)->getFont()->setBold(true);
            }
            $rowNum++;
        }

        $rowNum += 1;
        self::fillItemsTable($sheet, $discrepancies, $rowNum, $statusLabels, $categoryLabels);

        // Лист 2: Полная ведомость
        $allSheet = $spreadsheet->createSheet();
        $allSheet->setTitle('Полная ведомость');
        self::fillItemsTable($allSheet, $items, 1, $statusLabels, $categoryLabels);

        $spreadsheet->setActiveSheetIndex(0);

        $tmpBase = tempnam(sys_get_temp_dir(), 'ias_inv_xlsx_');
        if ($tmpBase === false) {
            throw new \RuntimeException('Не удалось создать временный файл акта инвентаризации.');
        }

        $file = $tmpBase . '.xlsx';
        @unlink($tmpBase);
        (new Xlsx($spreadsheet))->save($file);

        return $file;
    }

    /**
     * @param InventoryItem[] $items
     * @param array<string, string> $statusLabels
     * @param array<string, string> $categoryLabels
     */
    private static function fillItemsTable(
        \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet,
        array $items,
        int $startRow,
        array $statusLabels,
        array $categoryLabels
    ): void {
        $headers = [
            '№',
            'Код актива',
            'Бух. инв. номер',
            'Серийный номер',
            'Категория',
            'Наименование ТС',
            'Статус сверки',
            'Учётное помещение',
            'Фактическое помещение',
            'Учётный ответственный',
            'Отсканированный код',
            'Проверил',
            'Время сверки',
            'Примечание',
        ];

        foreach ($headers as $colIdx => $header) {
            $sheet->setCellValueExplicit(
                [$colIdx + 1, $startRow],
                self::neutralizeSpreadsheetValue($header),
                DataType::TYPE_STRING
            );
        }

        $lastColLetter = 'N';
        $headerRange = "A{$startRow}:{$lastColLetter}{$startRow}";
        $sheet->getStyle($headerRange)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '1E293B']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'E2E8F0'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
        ]);

        $row = $startRow + 1;
        foreach ($items as $idx => $item) {
            $eq = $item->equipment;
            $categoryCode = $eq ? (string) ($eq->accounting_category ?? Equipment::ACCOUNTING_CATEGORY_OS) : '';
            $values = [
                (string) ($idx + 1),
                $eq ? (string) ($eq->asset_code ?? '') : '',
                $eq ? (string) ($eq->inventory_number ?? '') : '',
                $eq ? (string) ($eq->serial_number ?? '') : '',
                $eq ? ($categoryLabels[$categoryCode] ?? $categoryCode) : '—',
                $eq ? (string) $eq->name : 'Не найдено в учёте (излишек)',
                $statusLabels[$item->reconciliation_status] ?? (string) $item->reconciliation_status,
                $item->expectedLocation ? $item->expectedLocation->name : '—',
                $item->actualLocation ? $item->actualLocation->name : '—',
                $item->expectedUser ? $item->expectedUser->full_name : '—',
                (string) ($item->scanned_code ?? ''),
                $item->scannedByUser ? $item->scannedByUser->full_name : '—',
                (string) ($item->scanned_at ?? ''),
                (string) ($item->note ?? ''),
            ];

            foreach ($values as $colIdx => $val) {
                $sheet->setCellValueExplicit(
                    [$colIdx + 1, $row],
                    self::neutralizeSpreadsheetValue($val),
                    DataType::TYPE_STRING
                );
            }
            $row++;
        }

        $widths = [
            'A' => 6,
            'B' => 16,
            'C' => 20,
            'D' => 20,
            'E' => 12,
            'F' => 34,
            'G' => 22,
            'H' => 20,
            'I' => 20,
            'J' => 26,
            'K' => 20,
            'L' => 24,
            'M' => 22,
            'N' => 28,
        ];
        foreach ($widths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
    }

    /**
     * Поиск активного оборудования по приоритету: asset_code -> serial_number -> inventory_number.
     */
    private static function findEquipmentByCode(string $code): ?Equipment
    {
        $baseCondition = ['is_deleted' => false, 'is_archived' => false];

        // 1. Точный (регистронезависимый) поиск по asset_code
        $eq = Equipment::find()
            ->where($baseCondition)
            ->andWhere(new Expression('UPPER(asset_code) = UPPER(:code)', [':code' => $code]))
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($eq !== null) {
            return $eq;
        }

        // 2. Поиск по serial_number (сначала точный, затем регистронезависимый)
        $eq = Equipment::find()
            ->where($baseCondition)
            ->andWhere(['serial_number' => $code])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($eq !== null) {
            return $eq;
        }

        $eq = Equipment::find()
            ->where($baseCondition)
            ->andWhere(new Expression('UPPER(serial_number) = UPPER(:code)', [':code' => $code]))
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($eq !== null) {
            return $eq;
        }

        // 3. Поиск по inventory_number (сначала точный, затем регистронезависимый)
        $eq = Equipment::find()
            ->where($baseCondition)
            ->andWhere(['inventory_number' => $code])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($eq !== null) {
            return $eq;
        }

        return Equipment::find()
            ->where($baseCondition)
            ->andWhere(new Expression('UPPER(inventory_number) = UPPER(:code)', [':code' => $code]))
            ->orderBy(['id' => SORT_ASC])
            ->one();
    }

    /**
     * Генерация уникального кода кампании вида INV-YYYY-NNN под транзакционной блокировкой.
     */
    private static function generateNextCampaignCode(): string
    {
        $year = date('Y');
        $prefix = 'INV-' . $year . '-';
        $db = Yii::$app->db;

        $db->createCommand(
            'SELECT pg_advisory_xact_lock(hashtext(:lock_key))',
            [':lock_key' => 'inventory_campaign_code_' . $year]
        )->execute();

        $existingCodes = (new Query())
            ->select('code')
            ->from(InventoryCampaign::tableName())
            ->where(['like', 'code', $prefix . '%', false])
            ->column();

        $maxNumber = 0;
        foreach ($existingCodes as $existing) {
            if (preg_match('/^INV-' . preg_quote($year, '/') . '-(\d+)$/', (string) $existing, $m)) {
                $num = (int) $m[1];
                if ($num > $maxNumber) {
                    $maxNumber = $num;
                }
            }
        }

        return sprintf('%s%03d', $prefix, $maxNumber + 1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function serializeItem(InventoryItem $item): array
    {
        $eq = $item->equipment;
        $statusLabels = InventoryItem::statusLabels();

        return [
            'id' => (int) $item->id,
            'campaign_id' => (int) $item->campaign_id,
            'equipment_id' => $item->equipment_id !== null ? (int) $item->equipment_id : null,
            'asset_code' => $eq ? (string) ($eq->asset_code ?? '') : null,
            'inventory_number' => $eq ? (string) ($eq->inventory_number ?? '') : null,
            'serial_number' => $eq ? ($eq->serial_number !== null ? (string) $eq->serial_number : null) : null,
            'accounting_category' => $eq ? (string) ($eq->accounting_category ?? Equipment::ACCOUNTING_CATEGORY_OS) : null,
            'equipment_name' => $eq ? (string) $eq->name : null,
            'equipment_type' => $eq ? $eq->resolveEquipmentTypeName() : null,
            'scanned_code' => $item->scanned_code,
            'expected_location_id' => $item->expected_location_id !== null ? (int) $item->expected_location_id : null,
            'expected_location_name' => $item->expectedLocation ? $item->expectedLocation->name : null,
            'actual_location_id' => $item->actual_location_id !== null ? (int) $item->actual_location_id : null,
            'actual_location_name' => $item->actualLocation ? $item->actualLocation->name : null,
            'expected_user_id' => $item->expected_user_id !== null ? (int) $item->expected_user_id : null,
            'expected_user_name' => $item->expectedUser ? $item->expectedUser->full_name : null,
            'reconciliation_status' => $item->reconciliation_status,
            'status_label' => $statusLabels[$item->reconciliation_status] ?? (string) $item->reconciliation_status,
            'scan_method' => $item->scan_method,
            'scanned_by' => $item->scanned_by !== null ? (int) $item->scanned_by : null,
            'scanned_by_name' => $item->scannedByUser ? $item->scannedByUser->full_name : null,
            'scanned_at' => $item->scanned_at ? (string) $item->scanned_at : null,
            'note' => $item->note,
        ];
    }

    /**
     * @return array{total: int, pending: int, matched: int, moved_location: int, moved_user: int, shortage: int, surplus: int, faulty: int, checked: int}
     */
    private static function emptyStats(): array
    {
        return [
            'total' => 0,
            'pending' => 0,
            'matched' => 0,
            'moved_location' => 0,
            'moved_user' => 0,
            'shortage' => 0,
            'surplus' => 0,
            'faulty' => 0,
            'checked' => 0,
        ];
    }

    /**
     * Нейтрализация формул Excel (=, +, -, @) при экспорте.
     *
     * @param mixed $value
     */
    private static function neutralizeSpreadsheetValue($value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && preg_match('/^[\t\r\n ]*[=+\-@]/u', $str)) {
            return "'" . $str;
        }

        return $str;
    }
}
