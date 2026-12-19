<?php

namespace app\models\entities;

use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

/**
 * Кампания инвентаризации (таблица tech_accounting.inventory_campaigns).
 *
 * @property int $id
 * @property string $code
 * @property string $title
 * @property string $scope_type
 * @property int|null $scope_location_id
 * @property string|null $order_number
 * @property string|null $order_date
 * @property string $status
 * @property string|null $notes
 * @property int|null $created_by
 * @property string $created_at
 * @property string|null $closed_at
 *
 * @property Location|null $scopeLocation
 * @property Users|null $createdByUser
 * @property InventoryItem[] $items
 */
class InventoryCampaign extends ActiveRecord
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_CLOSED = 'closed';
    public const STATUS_CANCELLED = 'cancelled';

    public const SCOPE_ALL = 'all';
    public const SCOPE_LOCATION = 'location';

    public static function tableName()
    {
        return 'inventory_campaigns';
    }

    public function rules()
    {
        return [
            [['code', 'title'], 'required'],
            [['code', 'title', 'order_number', 'notes'], 'filter', 'filter' => static function ($value) {
                if (!is_string($value)) {
                    return $value;
                }
                $trimmed = trim($value);
                return $trimmed === '' ? null : $trimmed;
            }],
            [['code'], 'string', 'max' => 64],
            [['code'], 'unique'],
            [['title'], 'string', 'max' => 255],
            [['scope_type'], 'string', 'max' => 32],
            [['scope_type'], 'default', 'value' => self::SCOPE_ALL],
            [['scope_type'], 'in', 'range' => [self::SCOPE_ALL, self::SCOPE_LOCATION]],
            [['scope_location_id', 'created_by'], 'integer'],
            [['scope_location_id'], 'required', 'when' => static function (self $model): bool {
                return $model->scope_type === self::SCOPE_LOCATION;
            }],
            [['order_number'], 'string', 'max' => 100],
            [['order_date'], 'date', 'format' => 'php:Y-m-d', 'skipOnEmpty' => true],
            [['status'], 'string', 'max' => 32],
            [['status'], 'default', 'value' => self::STATUS_ACTIVE],
            [['status'], 'in', 'range' => array_keys(self::statusLabels())],
            [['notes'], 'string'],
            [['created_at', 'closed_at'], 'safe'],
            [
                ['scope_location_id'],
                'exist',
                'targetClass' => Location::class,
                'targetAttribute' => ['scope_location_id' => 'id'],
                'skipOnEmpty' => true,
            ],
            [
                ['created_by'],
                'exist',
                'targetClass' => Users::class,
                'targetAttribute' => ['created_by' => 'id'],
                'skipOnEmpty' => true,
            ],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'code' => 'Код кампании',
            'title' => 'Наименование',
            'scope_type' => 'Область охвата',
            'scope_location_id' => 'Помещение',
            'order_number' => 'Номер приказа',
            'order_date' => 'Дата приказа',
            'status' => 'Статус',
            'notes' => 'Примечания',
            'created_by' => 'Создал',
            'created_at' => 'Дата создания',
            'closed_at' => 'Дата завершения',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_DRAFT => 'Черновик',
            self::STATUS_ACTIVE => 'В работе',
            self::STATUS_CLOSED => 'Завершена',
            self::STATUS_CANCELLED => 'Отменена',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function scopeLabels(): array
    {
        return [
            self::SCOPE_ALL => 'Все подразделения',
            self::SCOPE_LOCATION => 'По помещению',
        ];
    }

    public function getStatusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? (string) $this->status;
    }

    public function getScopeLabel(): string
    {
        return self::scopeLabels()[$this->scope_type] ?? (string) $this->scope_type;
    }

    public function getScopeLocation(): ActiveQuery
    {
        return $this->hasOne(Location::class, ['id' => 'scope_location_id']);
    }

    public function getCreatedByUser(): ActiveQuery
    {
        return $this->hasOne(Users::class, ['id' => 'created_by']);
    }

    public function getItems(): ActiveQuery
    {
        return $this->hasMany(InventoryItem::class, ['campaign_id' => 'id']);
    }
}
