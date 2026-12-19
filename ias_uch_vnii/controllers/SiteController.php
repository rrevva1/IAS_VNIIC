<?php

namespace app\controllers;

use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\Response;
use yii\filters\VerbFilter;
use app\models\forms\LoginForm;
use app\models\forms\ContactForm;
use app\components\AuditLog;
use app\components\DashboardAttentionService;
use app\models\entities\Users;

/**
 * SiteController обрабатывает основные действия сайта
 * Включает авторизацию, главную страницу, контакты и другие общие страницы
 */
class SiteController extends Controller
{
    /**
     * Определяет поведения контроллера
     */
    public function behaviors()
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'actions' => ['login', 'error', 'captcha'],
                        'allow' => true,
                    ],
                    [
                        'actions' => ['logout'],
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                    [
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
                'denyCallback' => static function () {
                    return Yii::$app->user->loginRequired();
                },
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'logout' => ['post'],
                ],
            ],
        ];
    }

    /**
     * Определяет действия контроллера
     */
    public function actions()
    {
        return [
            'error' => [
                'class' => 'yii\web\ErrorAction',
            ],
            'captcha' => [
                'class' => 'yii\captcha\CaptchaAction',
                'fixedVerifyCode' => YII_ENV_TEST ? 'testme' : null,
            ],
        ];
    }

    /**
     * Отображает главную страницу.
     *
     * @return string
     */
    public function actionIndex()
    {
        if (Yii::$app->user->isGuest) {
            return $this->redirect(['login']);
        }

        $identity = Yii::$app->user->identity;
        if (!$identity instanceof Users) {
            return $this->redirect(['/tasks/index']);
        }

        $dashboard = (new DashboardAttentionService($identity))->build();

        return $this->render('index', [
            'dashboard' => $dashboard,
        ]);
    }

    /**
     * Действие для авторизации.
     *
     * @return Response|string
     */
    public function actionLogin()
    {
        $this->layout = 'login';

        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $model = new LoginForm();

        if ($model->load(Yii::$app->request->post()) && $model->login()) {
            AuditLog::log('auth.login_success', 'user', (string) Yii::$app->user->id, 'success');
            return $this->redirect($this->resolveHomeUrl());
        }
    
        $model->password = '';

        return $this->render('login', [
            'model' => $model,
        ]);
    }

    /**
     * Действие для выхода из системы.
     *
     * @return Response
     */
    public function actionLogout()
    {
        $userId = Yii::$app->user->id;
        if ($userId !== null) {
            AuditLog::log('auth.logout', 'user', (string) $userId, 'success');
        }

        Yii::$app->user->logout();

        return $this->redirect(['login']);
    }

    /**
     * Отображает страницу контактов.
     *
     * @return Response|string
     */
    public function actionContact()
    {
        $model = new ContactForm();
        if ($model->load(Yii::$app->request->post()) && $model->contact(Yii::$app->params['adminEmail'])) {
            Yii::$app->session->setFlash('contactFormSubmitted');

            return $this->refresh();
        }
        return $this->render('contact', [
            'model' => $model,
        ]);
    }

    /**
     * Отображает страницу "О нас".
     *
     * @return string
     */
    public function actionAbout()
    {
        return $this->render('about');
    }

    /**
     * @return array<int, string>
     */
    private function resolveHomeUrl(): array
    {
        $identity = Yii::$app->user->identity;

        return $identity instanceof \app\models\entities\Users
            ? $identity->getHomeUrl()
            : ['/tasks/index'];
    }
}
