<?php

namespace app\models\forms;

use app\components\AuditLog;
use app\models\entities\Users;
use Yii;
use yii\base\Model;

/**
 * Форма входа (логин по email или username, пароль — password_hash).
 */
class LoginForm extends Model
{
    private const IP_MAX_ATTEMPTS = 15;
    private const IP_WINDOW_SECONDS = 900;
    private const INVALID_CREDENTIALS_MESSAGE = 'Неверный логин или пароль.';

    /** Логин: email или username */
    public $email;

    public $password;
    public $rememberMe = true;

    private $_user = false;

    public function rules()
    {
        return [
            [['email', 'password'], 'required', 'message' => 'Заполните поле «{attribute}».'],
            ['email', 'trim'],
            ['rememberMe', 'boolean'],
            ['password', 'validatePassword'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'email' => 'Email или логин',
            'password' => 'Пароль',
            'rememberMe' => 'Запомнить меня на этом компьютере',
        ];
    }

    public function validatePassword($attribute, $params)
    {
        if ($this->hasErrors()) {
            return;
        }

        if ($this->isIpThrottled()) {
            AuditLog::log('auth.login_failed', 'user', (string) $this->email, 'denied', [
                'reason' => 'ip_throttled',
            ]);
            $this->addError($attribute, 'Слишком много неудачных попыток входа. Повторите попытку позже.');
            return;
        }

        $user = $this->getUser();
        if (!$user || !$user->validatePassword($this->password)) {
            if ($user) {
                $user->recordFailedLogin();
            }
            $this->incrementIpThrottle();
            AuditLog::log(
                'auth.login_failed',
                'user',
                $user ? (string) $user->id : (string) $this->email,
                'denied',
                [
                    'login' => (string) $this->email,
                    'reason' => $user ? 'invalid_password' : 'user_not_found_or_locked',
                ]
            );
            $this->addError($attribute, self::INVALID_CREDENTIALS_MESSAGE);
        }
    }

    public function login()
    {
        if ($this->validate()) {
            $user = $this->getUser();
            if ($user && Yii::$app->user->login($user, $this->rememberMe ? 3600 * 24 * 30 : 0)) {
                $user->resetFailedLogins();
                return true;
            }
        }
        return false;
    }

    public function getUser()
    {
        if ($this->_user === false) {
            $this->_user = Users::findByUsername($this->email);
        }
        return $this->_user;
    }

    private function getIpThrottleKey(): string
    {
        $ip = (string) (Yii::$app->request->userIP ?? 'unknown');

        return 'login_fail_ip_' . sha1($ip);
    }

    private function isIpThrottled(): bool
    {
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : null;
        if ($cache === null) {
            return false;
        }

        $data = $cache->get($this->getIpThrottleKey());
        if (!is_array($data)) {
            return false;
        }

        $expiresAt = (int) ($data['expires_at'] ?? 0);
        if ($expiresAt <= time()) {
            $cache->delete($this->getIpThrottleKey());
            return false;
        }

        return (int) ($data['count'] ?? 0) >= self::IP_MAX_ATTEMPTS;
    }

    private function incrementIpThrottle(): int
    {
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : null;
        if ($cache === null) {
            return 0;
        }

        $key = $this->getIpThrottleKey();
        $now = time();
        $data = $cache->get($key);
        if (!is_array($data) || (int) ($data['expires_at'] ?? 0) <= $now) {
            $data = [
                'count' => 1,
                'expires_at' => $now + self::IP_WINDOW_SECONDS,
            ];
        } else {
            $data['count'] = (int) ($data['count'] ?? 0) + 1;
        }

        $ttl = max(1, (int) $data['expires_at'] - $now);
        $cache->set($key, $data, $ttl);

        return (int) $data['count'];
    }
}
