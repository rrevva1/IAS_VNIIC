<?php

namespace app\models\entities;

use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

/**
 * Позиция сверки в кампании инвентаризации (таблица tech_accounting.inventory_items).
 *
 * @property int $id
 * @property int $campaign_id
 * @property int|null $equipment_id
 * @property string|null $scanned_code
 * @property int|null $expected_location_id
 * @property int|null $expected_user_id
 * @property int|null $actual_location_id
 * @property int|null $actual_user_id
 * @property string $reconciliation_status
 * @property string|null $scan_method
 * @property int|null $scanned_by
 * @property string|null $scanned_at
 * @property string|null $note
 *
 * @property InventoryCampaign $campaign
 * @property Equipment|null $equipment
 * @property Location|null $expectedLocation
 * @property Location|null $actualLocation
 * @property Users|null $expectedUser
 * @property Users|null $actualUser
 * @property Users|null $scannedByUser
 */
class InventoryItem extends ActiveRecord
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_MATCHED = 'matched';
    public const STATUS_MOVED_LOCATION = 'moved_location';
    public const STATUS_MOVED_USER = 'moved_user';
    public const STATUS_SHORTAGE = 'shortage';
    public const STATUS_SURPLUS = 'surplus';
    public const STATUS_FAULTY = 'faulty';

    public static function tableName()
    {
        return 'inventory_items';
    }

    public function rules()
    {
        return [
            [['campaign_id'], 'required'],
            [
                [
                    'campaign_id',
                    'equipment_id',
                    'expected_location_id',
                    'expected_user_id',
                    'actual_location_id',
                    'actual_user_id',
                    'scanned_by',
                ],
                'integer',
            ],
            [['scanned_code'], 'string', 'max' => 64],
            [['reconciliation_status'], 'string', 'max' => 32],
            [['reconciliation_status'], 'default', 'value' => self::STATUS_PENDING],
            [['reconciliation_status'], 'in', 'range' => array_keys(self::statusLabels())],
            [['scan_method'], 'string', 'max' => 20],
            [['note'], 'string'],
            [['scanned_at'], 'safe'],
            [
                ['campaign_id'],
                'exist',
                'targetClass' => InventoryCampaign::class,
                'targetAttribute' => ['campaign_id' => 'id'],
            ],
            [
                ['equipment_id'],
                'exist',
                'targetClass' => Equipment::class,
                'targetAttribute' => ['equipment_id' => 'id'],
                'skipOnEmpty' => true,
            ],
            [
                ['expected_location_id'],
                'exist',
                'targetClass' => Location::class,
                'targetAttribute' => ['expected_location_id' => 'id'],
                'skipOnEmpty' => true,
            ],
            [
                ['actual_location_id'],
                'exist',
                'targetClass' => Location::class,
                'targetAttribute' => ['actual_location_id' => 'id'],
                'skipOnEmpty' => true,
            ],
            [
                ['expected_user_id'],
                'exist',
                'targetClass' => Users::class,
                'targetAttribute' => ['expected_user_id' => 'id'],
                'skipOnEmpty' => true,
            ],
            [
                ['actual_user_id'],
                'exist',
                'targetClass' => Users::class,
                'targetAttribute' => ['actual_user_id' => 'id'],
                'skipOnEmpty' => true,
            ],
            [
                ['scanned_by'],
                'exist',
                'targetClass' => Users::class,
                'targetAttribute' => ['scanned_by' => 'id'],
                'skipOnEmpty' => true,
            ],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'campaign_id' => 'Кампания',
            'equipment_id' => 'Техническое средство',
            'scanned_code' => 'Отсканированный код',
            'expected_location_id' => 'Учётное помещение',
            'expected_user_id' => 'Учётный ответственный',
            'actual_location_id' => 'Фактическое помещение',
            'actual_user_id' => 'Фактический ответственный',
            'reconciliation_status' => 'Статус сверки',
            'scan_method' => 'Способ сверки',
            'scanned_by' => 'Проверил',
            'scanned_at' => 'Время сверки',
            'note' => 'Примечание',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_PENDING => 'Не проверено',
            self::STATUS_MATCHED => 'Совпадает',
            self::STATUS_MOVED_LOCATION => 'Другое помещение',
            self::STATUS_MOVED_USER => 'Другой ответственный',
            self::STATUS_SHORTAGE => 'Недостача',
            self::STATUS_SURPLUS => 'Излишек',
            self::STATUS_FAULTY => 'Неисправно',
        ];
    }

    public function getStatusLabel(): string
    {
        return self::statusLabels()[$this->reconciliation_status] ?? (string) $this->reconciliation_status;
    }

    public function getCampaign(): ActiveQuery
    {
        return $this->hasOne(InventoryCampaign::class, ['id' => 'campaign_id']);
    }

    public function getEquipment(): ActiveQuery
    {
        return $this->hasOne(Equipment::class, ['id' => 'equipment_id']);
    }

    public function getExpectedLocation(): ActiveQuery
    {
        return $this->hasOne(Location::class, ['id' => 'expected_location_id']);
    }

    public function getActualLocation(): ActiveQuery
    {
        return $this->hasOne(Location::class, ['id' => 'actual_location_id']);
    }

    public function getExpectedUser(): ActiveQuery
    {
        return $this->hasOne(Users::class, ['id' => 'expected_user_id']);
    }

    public function getActualUser(): ActiveQuery
    {
        return $this->hasOne(Users::class, ['id' => 'actual_user_id']);
    }

    public function getScannedByUser(): ActiveQuery
    {
        return $this->hasOne(Users::class, ['id' => 'scanned_by']);
    }
}
