<?php

namespace app\models\entities;

use yii\db\ActiveRecord;

/**
 * Зашифрованный секрет единицы оборудования (таблица tech_accounting.equipment_secrets).
 *
 * @property int $id
 * @property int $equipment_id
 * @property string $secret_key
 * @property string $ciphertext
 * @property int|null $updated_by
 * @property string $updated_at
 *
 * @property Equipment $equipment
 * @property Users|null $updatedByUser
 */
class EquipmentSecret extends ActiveRecord
{
    public static function tableName()
    {
        return 'equipment_secrets';
    }

    public function rules()
    {
        return [
            [['equipment_id', 'secret_key', 'ciphertext'], 'required'],
            [['equipment_id', 'updated_by'], 'integer'],
            [['secret_key'], 'string', 'max' => 64],
            [['ciphertext'], 'string'],
            [['updated_at'], 'safe'],
            [
                ['equipment_id', 'secret_key'],
                'unique',
                'targetAttribute' => ['equipment_id', 'secret_key'],
            ],
            [
                ['equipment_id'],
                'exist',
                'targetClass' => Equipment::class,
                'targetAttribute' => ['equipment_id' => 'id'],
            ],
            [
                ['updated_by'],
                'exist',
                'targetClass' => Users::class,
                'targetAttribute' => ['updated_by' => 'id'],
                'skipOnEmpty' => true,
            ],
        ];
    }

    public function getEquipment()
    {
        return $this->hasOne(Equipment::class, ['id' => 'equipment_id']);
    }

    public function getUpdatedByUser()
    {
        return $this->hasOne(Users::class, ['id' => 'updated_by']);
    }
}
