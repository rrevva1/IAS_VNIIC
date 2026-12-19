<?php

namespace app\controllers;

use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;

/**
 * HelpDeskController - универсальный контроллер для перенаправления пользователей
 */
class HelpDeskController extends Controller
{
    public function behaviors()
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
                'denyCallback' => static function () {
                    return Yii::$app->user->loginRequired();
                },
            ],
        ];
    }

    /**
     * Перенаправляет пользователя на соответствующую страницу в зависимости от роли
     *
     * @return \yii\web\Response
     */
    public function actionIndex()
    {
        $user = Yii::$app->user->identity;

        if ($user && ($user->isSupportStaff() || $user->isUser())) {
            return $this->redirect(['/tasks/index']);
        }

        Yii::$app->session->setFlash('error', 'У вас не определена роль в системе.');
        return $this->redirect(['/site/index']);
    }
}
