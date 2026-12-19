<?php

namespace app\models\entities;

use app\models\dictionaries\DicEquipmentStatus;
use Yii;
use yii\db\ActiveRecord;

/**
 * Модель для таблицы "equipment" (оборудование/АРМ, схема tech_accounting).
 *
 * @property int $id
 * @property string $asset_code
 * @property string $accounting_category
 * @property string $inventory_number
 * @property string|null $serial_number
 * @property string $name
 * @property string|null $equipment_type
 * @property int|null $equipment_type_id
 * @property int $status_id
 * @property int|null $responsible_user_id
 * @property int $location_id
 * @property string|null $location_name Наименование помещения (ввод в форме)
 * @property string|null $description
 * @property string|null $supplier
 * @property string|null $purchase_date
 * @property string|null $commissioning_date
 * @property string|null $warranty_until
 * @property float|string|null $warranty_years Срок гарантии в годах (виртуальное поле формы)
 * @property string|null $archived_at
 * @property string|null $archive_reason
 * @property int|null $delivery_id
 * @property int|null $delivery_unit_id
 * @property bool $is_archived
 * @property bool $is_deleted
 * @property string $created_at
 * @property string $updated_at
 *
 * @property Users $responsibleUser
 * @property PartCharValues[] $partCharValues
 * @property Location $location
 * @property DicEquipmentStatus $equipmentStatus
 * @property EquipmentLink[] $parentLinks
 * @property EquipmentLink[] $childLinks
 * @property EquipmentDelivery|null $delivery
 * @property EquipmentDeliveryUnit|null $deliveryUnit
 * @property DeskAttachments[] $photos
 */
class Equipment extends ActiveRecord
{
    public const ACCOUNTING_CATEGORY_OS = 'os';
    public const ACCOUNTING_CATEGORY_MC04 = 'mc04';

    private const PHOTO_MAX_FILES = 20;

    private const PHOTO_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
    public ?string $equipment_type = null;

    /** @var float|string|null */
    public $warranty_years = null;

    /** @var string|null */
    public $location_name = null;

    private bool $_needsGeneratedAssetCode = false;

    public static function tableName()
    {
        return 'equipment';
    }

    public function rules()
    {
        $integerAttrs = ['status_id', 'responsible_user_id', 'location_id', 'delivery_id', 'delivery_unit_id'];
        if (EquipmentTypes::usesDictionary()) {
            $integerAttrs[] = 'equipment_type_id';
        }

        $rules = [
            [['name', 'status_id'], 'required'],
            [['inventory_number'], 'required', 'when' => static function (self $model): bool {
                return empty($model->delivery_unit_id);
            }],
            [['location_name'], 'required', 'when' => static function (self $model): bool {
                return empty($model->location_id) && empty($model->delivery_unit_id);
            }],
            [$integerAttrs, 'integer'],
            [['location_name'], 'string', 'max' => 150],
            [['name'], 'string', 'max' => 200],
            [['inventory_number'], 'string', 'max' => 100],
            [['serial_number'], 'filter', 'filter' => [static::class, 'normalizeSerialNumberValue']],
            [['serial_number'], 'string', 'max' => 150],
            [['serial_number'], 'unique', 'skipOnEmpty' => true],
            [['equipment_type'], 'string', 'max' => 100],
            [['description', 'supplier', 'archive_reason'], 'string'],
            [['purchase_date', 'commissioning_date', 'warranty_until', 'archived_at', 'created_at', 'updated_at'], 'safe'],
            [['warranty_years'], 'number', 'min' => 0, 'max' => 50],
            [['is_archived', 'is_deleted'], 'boolean'],
            [['status_id'], 'exist', 'targetClass' => DicEquipmentStatus::class, 'targetAttribute' => ['status_id' => 'id']],
            [['responsible_user_id'], 'exist', 'targetClass' => Users::class, 'targetAttribute' => ['responsible_user_id' => 'id']],
            [['location_id'], 'exist', 'targetClass' => Location::class, 'targetAttribute' => ['location_id' => 'id']],
            [['delivery_id'], 'exist', 'targetClass' => EquipmentDelivery::class, 'targetAttribute' => ['delivery_id' => 'id'], 'skipOnEmpty' => true],
            [['delivery_unit_id'], 'exist', 'targetClass' => EquipmentDeliveryUnit::class, 'targetAttribute' => ['delivery_unit_id' => 'id'], 'skipOnEmpty' => true],
        ];

        $schema = static::getTableSchema();
        if ($schema && isset($schema->columns['asset_code'])) {
            $rules[] = [['asset_code'], 'filter', 'filter' => [static::class, 'normalizeAssetCodeValue']];
            $rules[] = [['asset_code'], 'string', 'max' => 32];
            $rules[] = [['asset_code'], 'unique', 'skipOnEmpty' => true];
        }
        if ($schema && isset($schema->columns['accounting_category'])) {
            $rules[] = [['accounting_category'], 'string', 'max' => 20];
            $rules[] = [['accounting_category'], 'in', 'range' => [self::ACCOUNTING_CATEGORY_OS, self::ACCOUNTING_CATEGORY_MC04]];
            $rules[] = [['accounting_category'], 'default', 'value' => self::ACCOUNTING_CATEGORY_OS];
        }

        return $rules;
    }

    public function attributeLabels()
    {
        return [
            'id' => 'Идентификатор',
            'asset_code' => 'Код актива (штрихкод)',
            'accounting_category' => 'Категория учёта',
            'inventory_number' => 'Инвентарный номер',
            'serial_number' => 'Серийный номер',
            'name' => 'Наименование',
            'equipment_type' => 'Тип техники',
            'equipment_type_id' => 'Тип техники',
            'status_id' => 'Статус эксплуатации',
            'responsible_user_id' => 'Ответственный пользователь',
            'location_id' => 'Местоположение',
            'location_name' => 'Местоположение',
            'description' => 'Примечание',
            'supplier' => 'Поставщик',
            'purchase_date' => 'Дата закупки',
            'commissioning_date' => 'Дата ввода в эксплуатацию',
            'warranty_years' => 'Срок гарантии (лет)',
            'warranty_until' => 'Гарантия до',
            'archived_at' => 'Дата архивации',
            'archive_reason' => 'Причина архивации',
            'is_archived' => 'В архиве',
            'is_deleted' => 'Удалено',
            'created_at' => 'Дата создания',
            'updated_at' => 'Дата изменения',
        ];
    }

    public function afterFind()
    {
        parent::afterFind();
        $this->equipment_type = $this->resolveEquipmentTypeName();
        $this->warranty_years = static::deriveWarrantyYears(
            static::resolveWarrantyBaseDate($this->commissioning_date, $this->purchase_date),
            $this->warranty_until
        );
        if ($this->location_id && $this->location) {
            $this->location_name = $this->location->name;
        }
    }

    public function beforeValidate()
    {
        if (!parent::beforeValidate()) {
            return false;
        }

        $this->normalizeSerialNumberAttribute();

        $typeName = trim((string) $this->equipment_type);
        $schema = static::getTableSchema();

        if ($schema && isset($schema->columns['equipment_type'])) {
            $this->setAttribute('equipment_type', $typeName !== '' ? $typeName : null);
        } elseif (EquipmentTypes::usesDictionary()) {
            $typeId = $typeName !== '' ? EquipmentTypes::resolveIdByName($typeName) : null;
            $this->setAttribute('equipment_type_id', $typeId);
        }

        $this->applyWarrantyUntilFromYears();
        $this->applyLocationFromName();

        return true;
    }

    /**
     * Привязка location_id по введённому наименованию помещения (создание в справочнике при отсутствии).
     */
    private function applyLocationFromName(): void
    {
        $name = trim((string) ($this->location_name ?? ''));
        if ($name === '') {
            return;
        }

        $locationId = Location::resolveOrCreateByName($name);
        if ($locationId === null) {
            $this->addError(
                'location_name',
                'Не удалось сохранить местоположение в справочнике.'
            );

            return;
        }

        $this->location_id = $locationId;
    }

    public function afterValidate()
    {
        parent::afterValidate();
        $this->normalizeSerialNumberAttribute();
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        $this->normalizeSerialNumberAttribute();
        $this->applyWarrantyUntilFromYears();

        $schema = static::getTableSchema();
        $this->_needsGeneratedAssetCode = false;

        $category = self::ACCOUNTING_CATEGORY_OS;
        if ($schema && isset($schema->columns['accounting_category'])) {
            $rawCategory = trim((string) ($this->getAttribute('accounting_category') ?? ''));
            if ($rawCategory === '' || !in_array($rawCategory, [self::ACCOUNTING_CATEGORY_OS, self::ACCOUNTING_CATEGORY_MC04], true)) {
                $category = static::detectAccountingCategory($this->inventory_number);
                $this->setAttribute('accounting_category', $category);
            } else {
                $category = $rawCategory;
            }
        } else {
            $category = static::detectAccountingCategory($this->inventory_number);
        }

        if ($schema && isset($schema->columns['asset_code'])) {
            $normalizedAssetCode = static::normalizeAssetCodeValue($this->getAttribute('asset_code'));
            if ($normalizedAssetCode === null) {
                if ($insert) {
                    $this->setAttribute('asset_code', 'TMP-' . strtoupper(bin2hex(random_bytes(8))));
                    $this->_needsGeneratedAssetCode = true;
                } elseif (!empty($this->id)) {
                    $this->setAttribute('asset_code', static::buildUniqueAssetCode((int) $this->id, $category));
                }
            } else {
                $this->setAttribute('asset_code', $normalizedAssetCode);
            }
        }

        return true;
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);

        if ($this->_needsGeneratedAssetCode && !empty($this->id)) {
            $this->_needsGeneratedAssetCode = false;
            $schema = static::getTableSchema();
            if ($schema && isset($schema->columns['asset_code'])) {
                $category = isset($schema->columns['accounting_category'])
                    ? (string) ($this->getAttribute('accounting_category') ?: static::detectAccountingCategory($this->inventory_number))
                    : static::detectAccountingCategory($this->inventory_number);
                $generatedCode = static::buildUniqueAssetCode((int) $this->id, $category);
                static::updateAll(['asset_code' => $generatedCode], ['id' => (int) $this->id]);
                $this->setAttribute('asset_code', $generatedCode);
                $this->setOldAttribute('asset_code', $generatedCode);
            }
        }

        $significantFields = [
            'inventory_number',
            'serial_number',
            'name',
            'equipment_type',
            'equipment_type_id',
            'location_id',
            'status_id',
            'responsible_user_id',
            'is_deleted',
            'is_archived',
        ];

        $shouldInvalidate = $insert;
        if (!$shouldInvalidate) {
            foreach ($significantFields as $field) {
                if (array_key_exists($field, $changedAttributes)) {
                    $shouldInvalidate = true;
                    break;
                }
            }
        }

        if (!$shouldInvalidate) {
            return;
        }

        $userIds = [];
        if ($this->responsible_user_id !== null && (int) $this->responsible_user_id > 0) {
            $userIds[(int) $this->responsible_user_id] = (int) $this->responsible_user_id;
        }
        if (array_key_exists('responsible_user_id', $changedAttributes)) {
            $oldUserId = (int) $changedAttributes['responsible_user_id'];
            if ($oldUserId > 0) {
                $userIds[$oldUserId] = $oldUserId;
            }
        }

        foreach ($userIds as $userId) {
            \app\components\UserEquipmentCardService::invalidateByUserId($userId);
        }
    }

    /**
     * Базовая дата для расчёта гарантии: ввод в эксплуатацию, иначе закупка.
     */
    public static function resolveWarrantyBaseDate(?string $commissioningDate, ?string $purchaseDate): ?string
    {
        $commissioningDate = trim((string) $commissioningDate);
        if ($commissioningDate !== '') {
            return $commissioningDate;
        }
        $purchaseDate = trim((string) $purchaseDate);

        return $purchaseDate !== '' ? $purchaseDate : null;
    }

    /**
     * Дата окончания гарантии по сроку в годах от базовой даты.
     */
    public static function calculateWarrantyUntil(?string $baseDate, $years): ?string
    {
        if ($baseDate === null || trim($baseDate) === '') {
            return null;
        }
        $years = str_replace(',', '.', trim((string) $years));
        if ($years === '' || !is_numeric($years) || (float) $years <= 0) {
            return null;
        }

        try {
            $dt = new \DateTimeImmutable(trim($baseDate));
            $months = (int) round((float) $years * 12);

            return $dt->modify('+' . $months . ' months')->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Срок гарантии в годах по сохранённой дате окончания (для формы редактирования).
     *
     * @return float|null
     */
    public static function deriveWarrantyYears(?string $baseDate, ?string $warrantyUntil)
    {
        if ($baseDate === null || trim($baseDate) === '' || $warrantyUntil === null || trim($warrantyUntil) === '') {
            return null;
        }

        try {
            $start = new \DateTimeImmutable(trim($baseDate));
            $end = new \DateTimeImmutable(trim($warrantyUntil));
            if ($end < $start) {
                return null;
            }
            $days = (int) $start->diff($end)->days;
            $years = round($days / 365.25, 1);

            return $years > 0 ? $years : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    public function getWarrantyUntilDisplay(): string
    {
        $until = trim((string) $this->warranty_until);
        if ($until === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable($until))->format('d.m.Y');
        } catch (\Exception $e) {
            return $until;
        }
    }

    private function applyWarrantyUntilFromYears(): void
    {
        $years = $this->warranty_years;
        $baseDate = static::resolveWarrantyBaseDate($this->commissioning_date, $this->purchase_date);

        if ($years === null || $years === '') {
            $existingUntil = trim((string) $this->warranty_until);
            if ($existingUntil !== '' && $baseDate === null) {
                return;
            }
            $this->setAttribute('warranty_until', null);

            return;
        }

        $years = str_replace(',', '.', trim((string) $years));
        if ($years === '' || !is_numeric($years) || (float) $years <= 0) {
            $this->setAttribute('warranty_until', null);

            return;
        }

        $this->setAttribute('warranty_until', static::calculateWarrantyUntil($baseDate, $years));
    }

    /**
     * Пустой серийный номер → NULL (иначе '' нарушает uq_equipment_serial_number_not_null).
     *
     * @param mixed $value
     */
    public static function normalizeSerialNumberValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function normalizeSerialNumberAttribute(): void
    {
        $this->setAttribute('serial_number', static::normalizeSerialNumberValue($this->serial_number));
    }

    /**
     * @param mixed $value
     */
    public static function normalizeAssetCodeValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = strtoupper(trim((string) $value));

        return $value === '' ? null : $value;
    }

    /**
     * Определяет категорию учёта (ОС или МЦ.04) по бухгалтерскому инвентарному номеру.
     */
    public static function detectAccountingCategory(?string $inventoryNumber): string
    {
        $upper = mb_strtoupper(trim((string) $inventoryNumber), 'UTF-8');
        if ($upper !== '' && (str_starts_with($upper, 'МЦ') || str_starts_with($upper, 'MC'))) {
            return self::ACCOUNTING_CATEGORY_MC04;
        }

        return self::ACCOUNTING_CATEGORY_OS;
    }

    /**
     * Формирует канонический штрихкод актива: UTS-000123 или MC04-000142.
     */
    public static function formatAssetCode(int $id, string $category = self::ACCOUNTING_CATEGORY_OS): string
    {
        $prefix = $category === self::ACCOUNTING_CATEGORY_MC04 ? 'MC04-' : 'UTS-';

        return $prefix . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Генерирует уникальный asset_code с защитой от редкой коллизии при ручном вводе кодов.
     */
    private static function buildUniqueAssetCode(int $id, string $category): string
    {
        $code = static::formatAssetCode($id, $category);
        $collision = static::find()
            ->where(['asset_code' => $code])
            ->andWhere(['!=', 'id', $id])
            ->exists();

        if (!$collision) {
            return $code;
        }

        return substr($code . '-' . strtoupper(bin2hex(random_bytes(2))), 0, 32);
    }

    /**
     * @return array<string, string>
     */
    public static function accountingCategoryLabels(): array
    {
        return [
            self::ACCOUNTING_CATEGORY_OS => 'ОС',
            self::ACCOUNTING_CATEGORY_MC04 => 'МЦ.04',
        ];
    }

    /**
     * Наименование типа техники для форм и отображения (varchar или справочник).
     */
    public function resolveEquipmentTypeName(): ?string
    {
        $schema = static::getTableSchema();
        if ($schema && isset($schema->columns['equipment_type'])) {
            $value = $this->getAttribute('equipment_type');
            return $value !== null && $value !== '' ? (string) $value : null;
        }
        if (EquipmentTypes::usesDictionary()) {
            $typeId = $this->getAttribute('equipment_type_id');
            return EquipmentTypes::resolveNameById($typeId !== null && $typeId !== '' ? (int) $typeId : null);
        }

        return null;
    }

    public function getResponsibleUser()
    {
        return $this->hasOne(Users::class, ['id' => 'responsible_user_id']);
    }

    public function getLocation()
    {
        return $this->hasOne(Location::class, ['id' => 'location_id']);
    }

    public function getEquipmentStatus()
    {
        return $this->hasOne(DicEquipmentStatus::class, ['id' => 'status_id']);
    }

    public function getPartCharValues()
    {
        return $this->hasMany(PartCharValues::class, ['equipment_id' => 'id']);
    }

    public function getTaskEquipments()
    {
        return $this->hasMany(TaskEquipment::class, ['equipment_id' => 'id']);
    }

    public function getParentLinks()
    {
        return $this->hasMany(EquipmentLink::class, ['parent_equipment_id' => 'id']);
    }

    public function getChildLinks()
    {
        return $this->hasMany(EquipmentLink::class, ['child_equipment_id' => 'id']);
    }

    public function getMonitorLinks()
    {
        return $this->getParentLinks()->andWhere(['link_type' => EquipmentLink::TYPE_MONITOR]);
    }

    public function getDiskLinks()
    {
        return $this->getParentLinks()->andWhere(['link_type' => EquipmentLink::TYPE_DISK]);
    }

    public function getUpsLinks()
    {
        return $this->getParentLinks()->andWhere(['link_type' => EquipmentLink::TYPE_UPS]);
    }

    public function getDelivery()
    {
        return $this->hasOne(EquipmentDelivery::class, ['id' => 'delivery_id']);
    }

    public function getDeliveryUnit()
    {
        return $this->hasOne(EquipmentDeliveryUnit::class, ['id' => 'delivery_unit_id']);
    }

    /** Заявки, в которых указан этот актив */
    public function getTasks()
    {
        return $this->hasMany(Tasks::class, ['id' => 'task_id'])
            ->viaTable('task_equipment', ['equipment_id' => 'id']);
    }

    public function getEquipmentAttachmentLinks()
    {
        return $this->hasMany(EquipmentAttachment::class, ['equipment_id' => 'id']);
    }

    public function getPhotos()
    {
        return $this->hasMany(DeskAttachments::class, ['id' => 'attachment_id'])
            ->via('equipmentAttachmentLinks');
    }

    public function addPhoto(int $attachmentId): void
    {
        if ($attachmentId <= 0 || !$this->id) {
            return;
        }
        $exists = EquipmentAttachment::find()
            ->where(['equipment_id' => $this->id, 'attachment_id' => $attachmentId])
            ->exists();
        if ($exists) {
            return;
        }
        $link = new EquipmentAttachment();
        $link->equipment_id = (int) $this->id;
        $link->attachment_id = $attachmentId;
        $link->linked_by = Yii::$app->user->isGuest ? null : (int) Yii::$app->user->id;
        $link->save(false);
    }

    public function removePhoto(int $attachmentId): void
    {
        EquipmentAttachment::deleteAll([
            'equipment_id' => $this->id,
            'attachment_id' => $attachmentId,
        ]);
    }

    public static function getPhotoMaxFiles(): int
    {
        return self::PHOTO_MAX_FILES;
    }

    /**
     * @return string[]
     */
    public static function getPhotoExtensions(): array
    {
        return self::PHOTO_EXTENSIONS;
    }

    public function canEditPhotos(): bool
    {
        if ($this->isNewRecord || Yii::$app->user->isGuest) {
            return false;
        }
        $user = Yii::$app->user->identity;
        if ($user && $user->isAdministrator()) {
            return true;
        }

        return $user && (int) $this->responsible_user_id === (int) $user->id;
    }

    /**
     * Значения по умолчанию при создании (статус эксплуатации).
     */
    public function loadDefaultValues($skipIfSet = true)
    {
        parent::loadDefaultValues($skipIfSet);
        if ($this->status_id === null || $this->status_id === '') {
            $this->status_id = DicEquipmentStatus::getDefaultId();
        }

        return $this;
    }
}
