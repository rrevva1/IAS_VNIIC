<?php

namespace app\components;

use app\models\entities\Equipment;
use app\models\entities\Location;
use app\models\entities\UserEquipmentCard;
use app\models\entities\Users;
use Yii;
use yii\db\Expression;
use yii\db\Query;

class UserEquipmentCardService
{
    public static function isCardsTableReady(): bool
    {
        return Yii::$app->db->getTableSchema(UserEquipmentCard::tableName(), false) !== null;
    }

    public static function invalidateByUserId(?int $userId): void
    {
        if (!self::isCardsTableReady()) {
            return;
        }
        if (!$userId) {
            return;
        }

        $card = UserEquipmentCard::findOne(['user_id' => $userId]);
        if ($card === null) {
            return;
        }
        if (!$card->is_signed) {
            return;
        }

        $card->is_signed = false;
        $card->signed_at = null;
        $card->signed_by_admin_id = null;
        $card->version_no = (int) $card->version_no + 1;
        $card->save(false);
    }

    public static function ensureCardForUser(int $userId): ?UserEquipmentCard
    {
        if (!self::isCardsTableReady()) {
            return null;
        }
        $hasEquipment = Equipment::find()
            ->where(['responsible_user_id' => $userId, 'is_deleted' => false, 'is_archived' => false])
            ->exists();

        $card = UserEquipmentCard::findOne(['user_id' => $userId]);

        if (!$hasEquipment) {
            if ($card !== null) {
                $card->delete();
            }
            return null;
        }

        if ($card === null) {
            $card = new UserEquipmentCard();
            $card->user_id = $userId;
            $card->is_signed = false;
            $card->version_no = 1;
            $card->save(false);
        }

        $hash = self::buildSnapshotHash($userId);
        if ($card->last_snapshot_hash !== $hash) {
            $card->last_snapshot_hash = $hash;
            $card->is_signed = false;
            $card->signed_at = null;
            $card->signed_by_admin_id = null;
            $card->version_no = max(1, (int) $card->version_no + 1);
            $card->save(false);
        }

        return $card;
    }

    public static function buildSnapshotHash(int $userId): string
    {
        $select = self::getSnapshotEquipmentColumns();

        $rows = Equipment::find()
            ->select($select)
            ->where(['responsible_user_id' => $userId, 'is_deleted' => false, 'is_archived' => false])
            ->orderBy(['id' => SORT_ASC])
            ->asArray()
            ->all();

        return hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Пакетно создаёт отсутствующие карточки для пользователей с активной техникой (без записи для уже существующих).
     *
     * @param int[]|null $userIds Ограничить проверку указанными ID (null — все пользователи с активной техникой).
     * @return int Количество добавленных карточек.
     */
    public static function ensureMissingCardsBatch(?array $userIds = null): int
    {
        if (!self::isCardsTableReady()) {
            return 0;
        }

        $missingQuery = (new Query())
            ->select('e.responsible_user_id')
            ->distinct()
            ->from(['e' => Equipment::tableName()])
            ->innerJoin(['u' => Users::tableName()], 'u.id = e.responsible_user_id')
            ->leftJoin(['c' => UserEquipmentCard::tableName()], 'c.user_id = e.responsible_user_id')
            ->where(['e.is_deleted' => false, 'e.is_archived' => false])
            ->andWhere(['not', ['e.responsible_user_id' => null]])
            ->andWhere(['c.id' => null]);

        if ($userIds !== null) {
            $normalizedIds = array_values(array_unique(array_filter(
                array_map('intval', $userIds),
                static fn(int $id): bool => $id > 0
            )));
            if ($normalizedIds === []) {
                return 0;
            }
            $missingQuery->andWhere(['e.responsible_user_id' => $normalizedIds]);
        }

        $missingIds = array_values(array_unique(array_filter(
            array_map('intval', $missingQuery->column()),
            static fn(int $id): bool => $id > 0
        )));

        if ($missingIds === []) {
            return 0;
        }

        $snapshotColumns = self::getSnapshotEquipmentColumns();
        $equipmentRows = Equipment::find()
            ->select(array_merge(['responsible_user_id'], $snapshotColumns))
            ->where([
                'responsible_user_id' => $missingIds,
                'is_deleted' => false,
                'is_archived' => false,
            ])
            ->orderBy(['responsible_user_id' => SORT_ASC, 'id' => SORT_ASC])
            ->asArray()
            ->all();

        $byUser = [];
        foreach ($equipmentRows as $row) {
            $uid = (int) ($row['responsible_user_id'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            unset($row['responsible_user_id']);
            $byUser[$uid][] = $row;
        }

        $now = date('Y-m-d H:i:s');
        $insertRows = [];
        foreach ($missingIds as $uid) {
            $userEquipment = $byUser[$uid] ?? [];
            if ($userEquipment === []) {
                continue;
            }
            $hash = hash('sha256', json_encode($userEquipment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $insertRows[] = [$uid, false, 1, $hash, $now, $now];
        }

        if ($insertRows === []) {
            return 0;
        }

        $db = Yii::$app->db;
        $params = [];
        $sql = $db->getQueryBuilder()->batchInsert(
            UserEquipmentCard::tableName(),
            ['user_id', 'is_signed', 'version_no', 'last_snapshot_hash', 'created_at', 'updated_at'],
            $insertRows,
            $params
        );

        return (int) $db->createCommand($sql . ' ON CONFLICT (user_id) DO NOTHING', $params)->execute();
    }

    /**
     * Пакетная сводка закреплённой техники по пользователям (1 SQL-запрос): количество ТС и кабинет(ы).
     *
     * @param int[] $userIds
     * @return array<int, array{equipment_count: int, location_name: string}>
     */
    public static function getEquipmentSummaryBatch(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        $rows = (new Query())
            ->select([
                'user_id' => 'e.responsible_user_id',
                'equipment_count' => new Expression('COUNT(e.id)'),
                'location_name' => new Expression(
                    "COALESCE(STRING_AGG(DISTINCT NULLIF(TRIM(l.name), ''), ', ' ORDER BY NULLIF(TRIM(l.name), '')), '')"
                ),
            ])
            ->from(['e' => Equipment::tableName()])
            ->leftJoin(['l' => Location::tableName()], 'l.id = e.location_id')
            ->where([
                'e.responsible_user_id' => $ids,
                'e.is_deleted' => false,
                'e.is_archived' => false,
            ])
            ->groupBy('e.responsible_user_id')
            ->all();

        $summary = [];
        foreach ($rows as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            $locationName = trim((string) ($row['location_name'] ?? ''));
            $summary[$uid] = [
                'equipment_count' => (int) ($row['equipment_count'] ?? 0),
                'location_name' => $locationName !== '' ? $locationName : '—',
            ];
        }

        return $summary;
    }

    /**
     * @return string[]
     */
    private static function getSnapshotEquipmentColumns(): array
    {
        $schema = Equipment::getTableSchema();
        $select = ['id', 'inventory_number', 'serial_number', 'name', 'location_id', 'status_id'];
        if ($schema && isset($schema->columns['equipment_type'])) {
            $select[] = 'equipment_type';
        } elseif ($schema && isset($schema->columns['equipment_type_id'])) {
            $select[] = 'equipment_type_id';
        }

        return $select;
    }

    public static function buildCardData(int $userId): array
    {
        $user = Users::findOne($userId);
        $equipment = Equipment::find()
            ->with(['location', 'equipmentStatus'])
            ->where(['responsible_user_id' => $userId, 'is_deleted' => false, 'is_archived' => false])
            ->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        return [
            'user' => $user,
            'equipment' => $equipment,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }
}

