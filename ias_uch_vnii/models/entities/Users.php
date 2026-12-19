<?php

namespace app\models\entities;

use app\models\dictionaries\Roles;
use Yii;
use yii\web\IdentityInterface;

/**
 * Модель для таблицы "users" (схема tech_accounting).
 *
 * @property int $id
 * @property string|null $username
 * @property string $full_name
 * @property string|null $email
 * @property string|null $password_hash
 * @property bool $is_active
 * @property bool $is_locked
 *
 * @property Roles[] $roles через user_roles
 */
class Users extends \yii\db\ActiveRecord implements IdentityInterface
{
    /** @var string Виртуальное поле для ввода пароля */
    public $password_plain;

    /** @var string Подтверждение пароля (форма профиля) */
    public $password_confirm;

    /** @var int|string|null Кэш ID роли для формы (ленивая загрузка) */
    private $_roleId = null;

    /** @var bool Инициализирован ли role_id */
    private bool $_roleIdLoaded = false;

    /** @var string[]|null In-memory кэш кодов активных ролей пользователя */
    private ?array $_roleCodesCache = null;

    public static function tableName()
    {
        return 'users';
    }

    public function rules()
    {
        return [
            [['full_name'], 'required'],
            [['username'], 'string', 'max' => 100],
            [['position', 'department'], 'string', 'max' => 100],
            [['phone', 'room'], 'string', 'max' => 50],
            [['phone'], 'validateInternalPhone'],
            [['email'], 'string', 'max' => 150],
            [['full_name'], 'string', 'max' => 200],
            [['username'], 'unique'],
            [['email'], 'email'],
            [['is_active', 'is_locked', 'is_deleted'], 'boolean'],
            [['password_plain'], 'required', 'on' => 'create'],
            [['password_plain'], 'string', 'min' => 6, 'max' => 255, 'skipOnEmpty' => true],
            [['password_plain'], 'string', 'min' => 8, 'max' => 255, 'skipOnEmpty' => true, 'on' => 'ownProfile'],
            [['password_plain'], 'validatePasswordStrength', 'on' => 'ownProfile', 'skipOnEmpty' => true],
            [['password_confirm'], 'string', 'max' => 255, 'on' => 'ownProfile'],
            [['password_confirm'], 'validatePasswordConfirm', 'on' => 'ownProfile'],
            [['role_id'], 'integer'],
            [['role_id'], 'exist', 'skipOnEmpty' => true, 'targetClass' => Roles::class, 'targetAttribute' => ['role_id' => 'id']],
            [['full_name', 'email', 'password_plain'], 'filter', 'filter' => 'trim'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'username' => 'Логин',
            'full_name' => 'ФИО',
            'email' => 'Электронная почта',
            'password_hash' => 'Пароль (хэш)',
            'password_plain' => 'Новый пароль',
            'password_confirm' => 'Подтверждение пароля',
            'role_id' => 'Роль',
            'position' => 'Должность',
            'department' => 'Отдел',
            'phone' => 'Внутренний телефон',
            'room' => 'Кабинет',
        ];
    }

    /**
     * Поддержка поля room до и после миграции.
     *
     * @return string[]
     */
    public function attributes()
    {
        $parent = parent::attributes();
        if (!in_array('room', $parent, true)) {
            $parent[] = 'room';
        }

        return $parent;
    }

    /**
     * Проверка сложности пароля (сценарий ownProfile).
     */
    public function validatePasswordStrength(string $attribute): void
    {
        $password = (string) $this->$attribute;
        if ($password === '') {
            return;
        }

        if (mb_strlen($password) < 8) {
            $this->addError($attribute, 'Пароль должен содержать не менее 8 символов.');

            return;
        }

        $hasLower = (bool) preg_match('/[a-zа-яё]/u', $password);
        $hasUpper = (bool) preg_match('/[A-ZА-ЯЁ]/u', $password);
        $hasDigit = (bool) preg_match('/\d/u', $password);

        if (!$hasLower || !$hasUpper || !$hasDigit) {
            $this->addError(
                $attribute,
                'Пароль должен содержать строчные и прописные буквы, а также цифры.'
            );
        }
    }

    /**
     * Совпадение пароля и подтверждения (сценарий ownProfile).
     */
    public function validatePasswordConfirm(string $attribute): void
    {
        $password = trim((string) $this->password_plain);
        $confirm = trim((string) $this->$attribute);

        if ($password === '') {
            return;
        }

        if ($confirm === '') {
            $this->addError($attribute, 'Подтвердите новый пароль.');

            return;
        }

        if ($password !== $confirm) {
            $this->addError($attribute, 'Пароли не совпадают.');
        }
    }

    /**
     * Внутренний номер: формат X-XX, серии 4–8 (или пусто).
     */
    public function validateInternalPhone(string $attribute): void
    {
        \app\components\InternalPhoneHelper::validateAttribute($this, $attribute);
    }

    public function getRole()
    {
        $roleIds = $this->getActiveRoleIds();
        if (empty($roleIds)) {
            return null;
        }
        return Roles::findOne($roleIds[0]);
    }

    /**
     * Роли пользователя (через user_roles, только активные).
     *
     * @return \yii\db\ActiveQuery
     */
    public function getRoles()
    {
        return $this->hasMany(Roles::class, ['id' => 'role_id'])
            ->viaTable('user_roles', ['user_id' => 'id'], function ($q) {
                $q->andWhere(['user_roles.is_active' => true])
                    ->andWhere(['user_roles.revoked_at' => null]);
            });
    }

    private function getActiveRoleIds(): array
    {
        return UserRoles::find()
            ->select('role_id')
            ->where(['user_id' => $this->id, 'is_active' => true])
            ->andWhere(['revoked_at' => null])
            ->column();
    }

    public function isAdmin()
    {
        return $this->hasRoleCode('admin');
    }

    public function isUser()
    {
        return $this->hasRoleCode('user');
    }

    public function isAdministrator()
    {
        return $this->hasRoleCode('admin');
    }

    public function isRegularUser()
    {
        return $this->hasRoleCode('user');
    }

    public function isOperator(): bool
    {
        return $this->hasRoleCode('operator');
    }

    /**
     * Доступ к разделу «Задачи»: руководитель (admin) или сотрудник техподдержки (operator).
     */
    public function isSupportStaff(): bool
    {
        return $this->isAdministrator() || $this->isOperator();
    }

    /**
     * Доступ к разделу «Учёт ТС» (ARM): администратор и сотрудник техподдержки.
     */
    public function canAccessArm(): bool
    {
        return $this->isAdministrator() || $this->isOperator();
    }

    /**
     * Домашняя страница после входа.
     *
     * @return array<int, string>
     */
    public function getHomeUrl(): array
    {
        return ['/site/index'];
    }

    private function hasRoleCode(string $code): bool
    {
        if ($this->_roleCodesCache === null) {
            if ($this->id === null) {
                return false;
            }
            if ($this->isRelationPopulated('roles')) {
                $this->_roleCodesCache = array_values(array_map(
                    static fn ($role): string => (string) $role->role_code,
                    $this->roles
                ));
            } else {
                $this->_roleCodesCache = Roles::find()
                    ->select('role_code')
                    ->innerJoin('user_roles', 'user_roles.role_id = roles.id')
                    ->where(['user_roles.user_id' => $this->id, 'user_roles.is_active' => true])
                    ->andWhere(['user_roles.revoked_at' => null])
                    ->column();
            }
        }

        return in_array($code, $this->_roleCodesCache, true);
    }

    // ---------- IdentityInterface ----------

    /**
     * Базовый запрос для активных, не удалённых и незаблокированных пользователей.
     *
     * @return \yii\db\ActiveQuery
     */
    private static function findActiveUnlockedQuery()
    {
        return static::find()
            ->andWhere([
                'is_active' => true,
                'is_deleted' => false,
                'is_locked' => false,
            ])
            ->andWhere([
                'or',
                ['lock_until' => null],
                ['<=', 'lock_until', new \yii\db\Expression('NOW()')],
            ]);
    }

    public static function findIdentity($id)
    {
        return static::findActiveUnlockedQuery()
            ->andWhere(['id' => $id])
            ->one();
    }

    public static function findIdentityByAccessToken($token, $type = null)
    {
        return null;
    }

    public function getId()
    {
        return $this->getAttribute('id');
    }

    public function getAuthKey()
    {
        return null;
    }

    public function validateAuthKey($authKey)
    {
        return false;
    }

    public static function findByUsername($username)
    {
        return static::findActiveUnlockedQuery()
            ->andWhere(['or', ['username' => $username], ['email' => $username]])
            ->one();
    }

    public static function findByEmail($email)
    {
        return static::findActiveUnlockedQuery()
            ->andWhere(['email' => $email])
            ->one();
    }

    /**
     * Зафиксировать неудачную попытку входа и временно заблокировать учётную запись при превышении порога.
     */
    public function recordFailedLogin(int $maxAttempts = 5, int $lockMinutes = 15): void
    {
        if ($this->id === null) {
            return;
        }

        $maxAttempts = max(1, $maxAttempts);
        $lockMinutes = max(1, $lockMinutes);

        static::updateAll([
            'failed_login_attempts' => new \yii\db\Expression('COALESCE(failed_login_attempts, 0) + 1'),
            'lock_until' => new \yii\db\Expression(
                "CASE WHEN COALESCE(failed_login_attempts, 0) + 1 >= :maxAttempts THEN NOW() + (:lockMinutes * INTERVAL '1 minute') ELSE lock_until END",
                [':maxAttempts' => $maxAttempts, ':lockMinutes' => $lockMinutes]
            ),
        ], ['id' => $this->id]);

        $attempts = max(0, (int) $this->failed_login_attempts) + 1;
        $this->failed_login_attempts = $attempts;
        if ($attempts >= $maxAttempts) {
            $this->lock_until = date('c', time() + ($lockMinutes * 60));
        }
    }

    /**
     * Сбросить счётчик неудачных попыток входа и снять временную блокировку после успешного входа.
     */
    public function resetFailedLogins(): void
    {
        if ($this->id === null) {
            return;
        }

        $updates = [
            'failed_login_attempts' => 0,
            'lock_until' => null,
        ];
        if ($this->hasAttribute('last_login_at')) {
            $updates['last_login_at'] = new \yii\db\Expression('NOW()');
        }

        static::updateAll($updates, ['id' => $this->id]);

        $this->failed_login_attempts = 0;
        $this->lock_until = null;
        if ($this->hasAttribute('last_login_at')) {
            $this->last_login_at = date('c');
        }
    }

    public function validatePassword($password)
    {
        if (empty($this->password_hash) || empty($password)) {
            return false;
        }
        try {
            return Yii::$app->security->validatePassword($password, $this->password_hash);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function setPassword($password)
    {
        $this->password_hash = Yii::$app->security->generatePasswordHash($password);
    }

    public function generateAuthKey()
    {
        // В новой схеме нет поля auth_key
    }

    public function scenarios()
    {
        $s = parent::scenarios();
        $s['create'] = ['full_name', 'username', 'email', 'password_plain', 'role_id', 'position', 'department', 'phone', 'room'];
        $s['update'] = ['full_name', 'username', 'email', 'password_plain', 'role_id', 'position', 'department', 'phone', 'room'];
        $s['ownProfile'] = ['phone', 'room', 'password_plain', 'password_confirm'];
        return $s;
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        if (!empty($this->password_plain)) {
            $this->setPassword($this->password_plain);
            if ($this->hasAttribute('password_changed_at')) {
                $this->password_changed_at = date('Y-m-d H:i:s');
            }
            $this->password_plain = null;
        }
        return true;
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        if (
            $this->scenario !== 'ownProfile'
            && $this->_roleIdLoaded
            && $this->_roleId !== null
            && $this->_roleId !== ''
        ) {
            $this->assignRole((int) $this->_roleId);
        }

        $syncKeys = ['full_name', 'position', 'department', 'phone', 'room', 'is_active', 'is_deleted'];
        $needSync = $insert;
        if (!$needSync) {
            foreach ($syncKeys as $key) {
                if (array_key_exists($key, $changedAttributes)) {
                    $needSync = true;
                    break;
                }
            }
        }
        if ($needSync) {
            try {
                PhoneDirectory::syncFromUser($this);
            } catch (\Throwable $e) {
                Yii::warning('Users::afterSave phone directory sync: ' . $e->getMessage(), __METHOD__);
            }
        }
    }

    public function afterFind()
    {
        parent::afterFind();
        $this->_roleId = null;
        $this->_roleIdLoaded = false;
        $this->_roleCodesCache = null;
    }

    /**
     * Ленивое получение ID роли для форм без лишних SQL-запросов в afterFind().
     *
     * @return int|string|null
     */
    public function getRole_id()
    {
        if (!$this->_roleIdLoaded) {
            $this->_roleIdLoaded = true;
            if (!$this->isNewRecord && $this->id !== null) {
                $this->_roleId = $this->getRoleIdForForm();
            }
        }

        return $this->_roleId;
    }

    /**
     * Установка ID роли (из формы или поисковой модели).
     *
     * @param int|string|null $value
     */
    public function setRole_id($value): void
    {
        $this->_roleId = $value;
        $this->_roleIdLoaded = true;
    }

    public function getUsername()
    {
        return $this->username ?: $this->email;
    }

    public function getRoleName(): ?string
    {
        $role = $this->role;
        return $role ? $role->role_name : null;
    }

    public static function getUsersWithRoles()
    {
        return self::find()->joinWith(['roles'])->all();
    }

    public static function getUsersWithRussianRoles()
    {
        return self::find()
            ->innerJoin('user_roles', 'user_roles.user_id = users.id')
            ->innerJoin('roles', 'roles.id = user_roles.role_id')
            ->where(['user_roles.is_active' => true])
            ->andWhere(['user_roles.revoked_at' => null])
            ->andWhere(['in', 'roles.role_name', ['Администратор', 'Пользователь', 'администратор', 'пользователь']])
            ->all();
    }

    public static function getRolesList()
    {
        return \yii\helpers\ArrayHelper::map(Roles::find()->all(), 'id', 'role_name');
    }

    /**
     * Сотрудники техподдержки для назначения исполнителем заявки (admin, operator).
     *
     * @return array<int, string> id => full_name
     */
    public static function getSupportStaffList(): array
    {
        return static::find()
            ->alias('u')
            ->distinct()
            ->innerJoin(
                'user_roles ur',
                'ur.user_id = u.id AND ur.is_active = true AND ur.revoked_at IS NULL'
            )
            ->innerJoin('roles r', 'r.id = ur.role_id')
            ->where(['u.is_deleted' => false, 'u.is_active' => true])
            ->andWhere(['r.role_code' => ['operator', 'admin']])
            ->orderBy(['u.full_name' => SORT_ASC])
            ->select(['u.full_name', 'u.id'])
            ->indexBy('id')
            ->column();
    }

    /**
     * Может ли пользователь быть исполнителем заявки.
     */
    public static function canBeTaskExecutor(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return array_key_exists($userId, static::getSupportStaffList());
    }

    public function getRoleDisplayName()
    {
        $role = $this->role;
        if (!$role) {
            return 'Не назначена';
        }
        $map = [
            'admin' => 'Администратор',
            'user' => 'Пользователь',
            'operator' => 'Сотрудник техподдержки',
        ];
        return $map[$role->role_code] ?? $role->role_name;
    }

    public function getDisplayName()
    {
        return $this->full_name ?: $this->email ?: $this->username ?: (string) $this->id;
    }

    /**
     * Компактное ФИО для сайдбара: «Кулаков Д.Д.».
     */
    public function getSidebarDisplayName(): string
    {
        $formatted = self::formatSurnameWithInitials($this->full_name);
        if ($formatted !== '') {
            return $formatted;
        }

        return $this->getDisplayName();
    }

    /**
     * @param string|null $fullName полное ФИО (Фамилия Имя Отчество)
     */
    public static function formatSurnameWithInitials(?string $fullName): string
    {
        $fullName = trim((string) $fullName);
        if ($fullName === '') {
            return '';
        }

        $parts = preg_split('/\s+/u', $fullName, -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false || $parts === []) {
            return '';
        }

        $surname = array_shift($parts);
        if ($parts === []) {
            return $surname;
        }

        $initials = [];
        foreach ($parts as $part) {
            $letter = mb_substr($part, 0, 1, 'UTF-8');
            if ($letter !== '') {
                $initials[] = mb_strtoupper($letter, 'UTF-8') . '.';
            }
        }

        return $surname . ($initials !== [] ? ' ' . implode('', $initials) : '');
    }

    /**
     * Назначить одну роль пользователю (для формы: одна роль в выпадающем списке).
     * Создаёт или обновляет запись в user_roles.
     */
    public function assignRole(int $roleId): bool
    {
        $existing = UserRoles::find()
            ->where(['user_id' => $this->id, 'role_id' => $roleId, 'is_active' => true])
            ->andWhere(['revoked_at' => null])
            ->one();
        if ($existing) {
            $this->_roleId = $roleId;
            $this->_roleIdLoaded = true;
            $this->_roleCodesCache = null;
            return true;
        }
        UserRoles::updateAll(['revoked_at' => date('Y-m-d H:i:s'), 'is_active' => false], ['user_id' => $this->id]);
        $ur = new UserRoles();
        $ur->user_id = $this->id;
        $ur->role_id = $roleId;
        $ur->assigned_at = date('Y-m-d H:i:s');
        $saved = $ur->save(false);
        $this->_roleCodesCache = null;
        $this->_roleId = $roleId;
        $this->_roleIdLoaded = true;
        if ($this->isRelationPopulated('roles')) {
            unset($this->roles);
        }

        return $saved;
    }

    /**
     * Получить ID текущей (первой активной) роли для формы.
     */
    public function getRoleIdForForm(): ?int
    {
        if ($this->isRelationPopulated('roles')) {
            return !empty($this->roles) ? (int) $this->roles[0]->id : null;
        }
        $ids = $this->getActiveRoleIds();
        return $ids ? (int) $ids[0] : null;
    }
}
