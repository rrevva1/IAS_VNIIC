<?php

namespace app\controllers;

use Yii;
use app\models\entities\Tasks;
use app\models\entities\Users;
use app\models\entities\Equipment;
use app\models\entities\Location;
use app\models\search\TasksSearch;
use app\models\dictionaries\DicTaskStatus;
use app\models\entities\DeskAttachments;
use app\models\entities\TaskAttachments;
use app\components\TaskHistoryFormatter;
use app\models\entities\TaskHistory;
use app\models\entities\WorkTask;
use app\models\entities\WorkTaskAttachments;
use app\models\entities\WorkTaskExecutor;
use app\components\AuditLog;
use app\components\TaskStatisticsService;
use app\components\WorkTaskService;
use app\components\RealtimeSyncService;
use yii\db\Expression;
use yii\db\Query;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;
use yii\web\UploadedFile;
use yii\web\Response;
use yii\helpers\Json;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * TasksController реализует CRUD операции для модели Tasks.
 */
class TasksController extends Controller
{
    /**
     * Определяет поведения контроллера
     */
    public function behaviors()
    {
        $statsActions = [
            'statistics',
            'statistics-get-grid-data',
            'movement-history',
            'movement-history-get-grid-data',
            'export-user-stats',
            'export-executor-stats',
            'export-user-stats-html',
            'export-user-stats-pdf',
            'export-executor-stats-html',
            'export-executor-stats-pdf',
        ];

        return array_merge(
            parent::behaviors(),
            [
                'verbs' => [
                    'class' => VerbFilter::class,
                    'actions' => [
                        'delete' => ['POST'],
                        'bulk-delete' => ['POST'],
                        'delete-attachment' => ['POST'],
                        'change-status' => ['POST'],
                        'assign-executor' => ['POST'],
                        'update-comment' => ['POST'],
                    ],
                ],
                'access' => [
                    'class' => \yii\filters\AccessControl::class,
                    'rules' => [
                        [
                            'actions' => $statsActions,
                            'allow' => true,
                            'roles' => ['@'],
                            'matchCallback' => static function () {
                                $user = Yii::$app->user->identity;

                                return $user && $user->canAccessArm();
                            },
                        ],
                        [
                            'actions' => $statsActions,
                            'allow' => false,
                        ],
                        [
                            'allow' => true,
                            'roles' => ['@'],
                        ],
                    ],
                    'denyCallback' => static function () {
                        if (Yii::$app->user->isGuest) {
                            return Yii::$app->user->loginRequired();
                        }
                        throw new \yii\web\ForbiddenHttpException('Доступ запрещён.');
                    },
                ],
            ]
        );
    }

    /**
     * Отображает список заявок (AG Grid).
     *
     * @return string
     */
    public function actionIndex()
    {
        $taskStatuses = \app\models\dictionaries\DicTaskStatus::getIndexTabStatuses();

        return $this->render('index', [
            'taskStatuses' => $taskStatuses,
            'canCreateTask' => $this->canUserCreateTask(),
        ]);
    }

    /**
     * Создание заявки: пользователи предприятия и сотрудники техподдержки.
     */
    private function canUserCreateTask(): bool
    {
        $user = Yii::$app->user->identity;

        return $user && ($user->isRegularUser() || $user->isSupportStaff());
    }

    /**
     * Открытие карточки заявки (редирект на список с модальным окном).
     *
     * @param int $id
     * @return \yii\web\Response
     * @throws NotFoundHttpException если модель не найдена
     */
    public function actionView($id)
    {
        $model = $this->findModel($id);
        if (!$this->canUserAccessTask($model)) {
            throw new \yii\web\ForbiddenHttpException('Нет доступа к этой заявке.');
        }

        return $this->redirect(['index', 'task' => (int) $model->id]);
    }

    /**
     * Карточка заявки для модального окна (GET — HTML).
     *
     * @param int $id
     * @return string
     * @throws NotFoundHttpException если модель не найдена
     */
    public function actionViewModal($id)
    {
        $model = $this->findModel($id);
        if (!$this->canUserAccessTask($model)) {
            throw new \yii\web\ForbiddenHttpException('Нет доступа к этой заявке.');
        }

        return $this->renderAjax('_view_content', array_merge(
            $this->getTaskViewParams($model),
            ['isModal' => true]
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function getTaskViewParams(Tasks $model): array
    {
        $model = Tasks::find()
            ->where(['id' => $model->id])
            ->with(['status', 'requester', 'executor', 'linkedWorkTask.executors', 'taskAttachments'])
            ->one() ?? $model;

        $taskHistory = TaskHistory::find()
            ->where(['task_id' => $model->id])
            ->with('changedByUser')
            ->orderBy(['changed_at' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(30)
            ->all();

        return [
            'model' => $model,
            'taskHistory' => $taskHistory,
            'taskHistoryItems' => (new TaskHistoryFormatter($taskHistory))->formatAll($taskHistory),
            'canEditExecutorComment' => $this->canUserEditExecutorComment(),
        ];
    }

    /**
     * Создает новую заявку.
     * В случае успеха браузер будет перенаправлен на страницу 'index'.
     * @return string|\yii\web\Response
     */
    public function actionCreate()
    {
        if (!$this->canUserCreateTask()) {
            throw new \yii\web\ForbiddenHttpException('Создание заявки недоступно для вашей роли.');
        }

        $model = new Tasks();
        $model->setScenario(Tasks::SCENARIO_USER_CREATE);

        if ($this->request->isPost) {
            if ($model->load($this->request->post())) {
                $this->sanitizeTaskEquipmentIds($model);
                // Устанавливаем автора как текущего пользователя и статус по умолчанию
                $model->requester_id = (int) Yii::$app->user->id;
                $model->status_id = DicTaskStatus::getDefaultStatusId();
                
                $model->uploadFiles = $this->resolveTaskUploadFiles($model);
                
                if ($model->save()) {
                    $model->uploadFiles();
                    $this->ensureLinkedWorkTask($model);
                    AuditLog::log('task.create', 'task', $model->id, 'success');
                    Yii::$app->session->setFlash('success', 'Заявка успешно создана.');
                    
                    /** Если это AJAX запрос, устанавливаем заголовок перенаправления */
                    if ($this->request->isAjax) {
                        $this->response->headers->set('X-Redirect-Url', \yii\helpers\Url::to(['index']));
                        return $this->redirect(['index']);
                    }
                    
                    return $this->redirect(['index']);
                }
            }
        } else {
            $model->loadDefaultValues();
            $this->prefillTaskContactPhone($model);
            $this->prefillTaskRoomNumber($model);
            $this->prefillTaskRequestCategory($model);
        }

        return $this->render('create', [
            'model' => $model,
            'equipmentList' => $this->getEquipmentList(),
        ]);
    }

    /**
     * Подставляет категорию заявки из query-параметра (например, из справочника).
     */
    private function prefillTaskRequestCategory(Tasks $model): void
    {
        if (!empty($model->request_category)) {
            return;
        }
        $category = trim((string) Yii::$app->request->get('request_category', ''));
        $allowed = array_keys(Tasks::requestCategoryLabels());
        if ($category !== '' && in_array($category, $allowed, true)) {
            $model->request_category = $category;
            if ($category === Tasks::CATEGORY_PHONE_DIRECTORY_UPDATE && empty($model->description)) {
                $model->description = "Прошу актуализировать данные в телефонном справочнике.\n\n"
                    . "ФИО / служба:\n"
                    . "Текущий номер (если известен):\n"
                    . "Правильный номер / исправление:\n"
                    . "Кабинет (если нужно):\n";
            }
        }
    }

    private function getEquipmentList(): array
    {
        $query = Equipment::find()
            ->where(['is_archived' => false])
            ->orderBy(['inventory_number' => SORT_ASC]);

        $identity = Yii::$app->user->identity;
        if (!$identity instanceof Users || !$identity->isSupportStaff()) {
            $query->andWhere(['responsible_user_id' => (int) Yii::$app->user->id]);
        }

        $rows = $query->all();
        $list = [];
        foreach ($rows as $e) {
            $list[$e->id] = $e->inventory_number . ' — ' . ($e->name ?: 'Без названия');
        }
        return $list;
    }

    /**
     * Для обычного пользователя оставляет только технику, закреплённую за ним.
     */
    private function sanitizeTaskEquipmentIds(Tasks $model): void
    {
        $identity = Yii::$app->user->identity;
        if ($identity instanceof Users && $identity->isSupportStaff()) {
            return;
        }

        if (!is_array($model->equipment_ids) || $model->equipment_ids === []) {
            $model->equipment_ids = [];
            return;
        }

        $requestedIds = array_values(array_unique(array_filter(
            array_map('intval', $model->equipment_ids),
            static fn (int $id): bool => $id > 0
        )));

        if ($requestedIds === []) {
            $model->equipment_ids = [];
            return;
        }

        $allowedIds = Equipment::find()
            ->select('id')
            ->where([
                'id' => $requestedIds,
                'responsible_user_id' => (int) Yii::$app->user->id,
                'is_archived' => false,
            ])
            ->column();

        $model->equipment_ids = array_map('intval', $allowedIds);
    }

    /**
     * Подставляет телефон из профиля пользователя в форму новой заявки.
     */
    private function prefillTaskContactPhone(Tasks $model): void
    {
        if (!empty($model->contact_phone)) {
            return;
        }
        $user = Yii::$app->user->identity;
        if ($user && !empty($user->phone)) {
            $model->contact_phone = $user->phone;
        }
    }

    /**
     * Подставляет номер помещения по закреплённой за пользователем технике.
     */
    private function prefillTaskRoomNumber(Tasks $model): void
    {
        if (!empty($model->room_number)) {
            return;
        }
        $room = $this->resolveUserPrimaryRoomNumber();
        if ($room !== null && $room !== '') {
            $model->room_number = $room;
        }
    }

    /**
     * Наиболее частое помещение по location_id техники пользователя.
     */
    private function resolveUserPrimaryRoomNumber(?int $userId = null): ?string
    {
        $userId = $userId ?? (int) Yii::$app->user->id;
        if ($userId <= 0) {
            return null;
        }

        try {
            $row = (new \yii\db\Query())
                ->from(['e' => Equipment::tableName()])
                ->select(['l.name', 'cnt' => 'COUNT(*)'])
                ->innerJoin(['l' => Location::tableName()], 'l.id = e.location_id')
                ->where([
                    'e.responsible_user_id' => $userId,
                    'e.is_deleted' => false,
                    'e.is_archived' => false,
                ])
                ->groupBy(['l.id', 'l.name'])
                ->orderBy(['cnt' => SORT_DESC, 'l.name' => SORT_ASC])
                ->limit(1)
                ->one();

            $name = $row && !empty($row['name']) ? trim((string) $row['name']) : '';

            return $name !== '' ? $name : null;
        } catch (\Throwable $e) {
            Yii::warning('resolveUserPrimaryRoomNumber: ' . $e->getMessage(), 'tasks');

            return null;
        }
    }

    /**
     * Создает новую заявку через AJAX в модальном окне
     * Обрабатывает как GET запросы (отображение формы), так и POST запросы (сохранение данных)
     * 
     * @return string|array Возвращает HTML формы для GET запроса или JSON ответ для POST
     */
    public function actionCreateModal()
    {
        if (!$this->canUserCreateTask()) {
            throw new \yii\web\ForbiddenHttpException('Создание заявки недоступно для вашей роли.');
        }

        $model = new Tasks();
        $model->setScenario(Tasks::SCENARIO_USER_CREATE);

        /** Если это POST запрос (отправка формы) */
        if ($this->request->isPost) {
            if ($model->load($this->request->post())) {
                $this->sanitizeTaskEquipmentIds($model);
                $model->requester_id = (int) Yii::$app->user->id;
                $model->status_id = DicTaskStatus::getDefaultStatusId();
                
                /** Загружаем файлы из запроса */
                $model->uploadFiles = $this->resolveTaskUploadFiles($model);
                
                if ($model->save()) {
                    /** Загружаем файлы после сохранения задачи */
                    $model->uploadFiles();

                    $this->ensureLinkedWorkTask($model);
                    AuditLog::log('task.create', 'task', $model->id, 'success');

                    /** Возвращаем JSON ответ об успехе */
                    Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
                    return [
                        'success' => true,
                        'message' => 'Заявка успешно создана!' . 
                            (is_array($model->uploadFiles) && count($model->uploadFiles) > 0 ? 
                            ' Загружено файлов: ' . count($model->uploadFiles) : ''),
                        'task_id' => $model->id,
                        'attachments_count' => count($model->getAllAttachments())
                    ];
                } else {
                    /** Возвращаем ошибки валидации в JSON формате */
                    Yii::error('Ошибки валидации модели: ' . json_encode($model->errors), 'tasks');
                    Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
                    return [
                        'success' => false,
                        'errors' => $model->errors,
                        'message' => 'Ошибка при создании заявки'
                    ];
                }
            } else {
                Yii::error('Не удалось загрузить данные в модель', 'tasks');
            }
        } else {
            /** Если это GET запрос - загружаем значения по умолчанию */
            $model->loadDefaultValues();
            $this->prefillTaskContactPhone($model);
            $this->prefillTaskRoomNumber($model);
            $this->prefillTaskRequestCategory($model);
        }

        return $this->renderAjax('_form', [
            'model' => $model,
            'isUpdate' => false,
        ]);
    }

    /**
     * Редактирование заявки в модальном окне (GET — HTML формы, POST — JSON).
     *
     * @param int $id
     * @return string|array|\yii\web\Response
     * @throws NotFoundHttpException
     * @throws \yii\web\ForbiddenHttpException
     */
    public function actionUpdateModal($id)
    {
        $model = $this->findModel($id);
        if (!$this->canUserAccessTask($model)) {
            throw new \yii\web\ForbiddenHttpException('Нет доступа к этой заявке.');
        }

        $canEditExecutorComment = $this->canUserEditExecutorComment();
        $model->setScenario($canEditExecutorComment ? Tasks::SCENARIO_SUPPORT_UPDATE : Tasks::SCENARIO_USER_UPDATE);

        if ($this->request->isPost) {
            $oldComment = $model->comment;
            $post = $this->request->post();
            if (!$canEditExecutorComment) {
                unset($post['Tasks']['comment']);
            }
            if ($model->load($post)) {
                $this->sanitizeTaskEquipmentIds($model);
                $model->uploadFiles = $this->resolveTaskUploadFiles($model);
                if ($model->save()) {
                    $model->uploadFiles();
                    if ($canEditExecutorComment && (string) $model->comment !== (string) $oldComment) {
                        TaskHistory::log($model->id, 'comment', (string) $oldComment, (string) $model->comment);
                    }
                    AuditLog::log('task.update', 'task', $model->id, 'success');
                    Yii::$app->response->format = Response::FORMAT_JSON;

                    return [
                        'success' => true,
                        'message' => 'Заявка №' . $model->id . ' успешно обновлена.',
                        'task_id' => (int) $model->id,
                    ];
                }

                Yii::$app->response->format = Response::FORMAT_JSON;

                return [
                    'success' => false,
                    'errors' => $model->errors,
                    'message' => 'Не удалось сохранить изменения',
                ];
            }

            Yii::$app->response->format = Response::FORMAT_JSON;

            return [
                'success' => false,
                'message' => 'Не удалось принять данные формы.',
            ];
        }

        return $this->renderAjax('_form', [
            'model' => $model,
            'isUpdate' => true,
            'canEditExecutorComment' => $this->canUserEditExecutorComment(),
        ]);
    }

    /**
     * Обновляет существующую заявку.
     * В случае успеха браузер будет перенаправлен на страницу 'view'.
     * @param int $id
     * @return string|\yii\web\Response
     * @throws NotFoundHttpException если модель не найдена
     */
    public function actionUpdate($id)
    {
        $model = $this->findModel($id);
        if (!$this->canUserAccessTask($model)) {
            throw new \yii\web\ForbiddenHttpException('Нет доступа к этой заявке.');
        }
        $canEditExecutorComment = $this->canUserEditExecutorComment();
        $model->setScenario($canEditExecutorComment ? Tasks::SCENARIO_SUPPORT_UPDATE : Tasks::SCENARIO_USER_UPDATE);

        if ($this->request->isPost) {
            $oldComment = $model->comment;
            $post = $this->request->post();
            if (!$canEditExecutorComment) {
                unset($post['Tasks']['comment']);
            }
            if ($model->load($post)) {
                $this->sanitizeTaskEquipmentIds($model);
                $model->uploadFiles = $this->resolveTaskUploadFiles($model);
                if ($model->save()) {
                    $model->uploadFiles();
                    if ($canEditExecutorComment && (string) $model->comment !== (string) $oldComment) {
                        TaskHistory::log($model->id, 'comment', (string) $oldComment, (string) $model->comment);
                    }
                    AuditLog::log('task.update', 'task', $model->id, 'success');
                    Yii::$app->session->setFlash('success', 'Заявка успешно обновлена.');
                    return $this->redirect(['view', 'id' => $model->id]);
                }
            }
        }

        return $this->render('update', [
            'model' => $model,
            'equipmentList' => $this->getEquipmentList(),
            'canEditExecutorComment' => $this->canUserEditExecutorComment(),
        ]);
    }

    /**
     * Удаляет существующую заявку.
     * В случае успеха браузер будет перенаправлен на страницу 'index'.
     * @param int $id
     * @return \yii\web\Response
     * @throws NotFoundHttpException если модель не найдена
     */
    public function actionDelete($id)
    {
        if (!Yii::$app->user->identity || !Yii::$app->user->identity->isAdministrator()) {
            throw new \yii\web\ForbiddenHttpException('Удаление заявки разрешено только администратору.');
        }

        $taskId = (int) $id;
        try {
            $this->deleteTaskById($taskId);
        } catch (\Throwable $e) {
            Yii::error('Ошибка удаления заявки #' . $taskId . ': ' . $e->getMessage(), 'tasks');
            Yii::$app->session->setFlash('error', 'Не удалось удалить заявку. Повторите попытку или обратитесь к администратору.');
            return $this->redirect(['view', 'id' => $taskId]);
        }

        Yii::$app->session->setFlash('success', 'Заявка успешно удалена.');
        return $this->redirect(['index']);
    }

    /**
     * Массовое удаление заявок (только администратор, JSON).
     *
     * @return array
     */
    public function actionBulkDelete()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        if (!Yii::$app->user->identity || !Yii::$app->user->identity->isAdministrator()) {
            throw new \yii\web\ForbiddenHttpException('Удаление заявок разрешено только администратору.');
        }

        $ids = Yii::$app->request->post('ids', []);
        if (!is_array($ids)) {
            $ids = [];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function ($id) {
            return $id > 0;
        })));

        if (count($ids) < 1) {
            return [
                'success' => false,
                'message' => 'Выберите хотя бы одну заявку для удаления.',
            ];
        }

        $deleted = 0;
        $failed = [];

        foreach ($ids as $taskId) {
            try {
                $this->deleteTaskById($taskId);
                $deleted++;
            } catch (\Throwable $e) {
                Yii::error('Ошибка массового удаления заявки #' . $taskId . ': ' . $e->getMessage(), 'tasks');
                $failed[] = $taskId;
            }
        }

        if ($deleted === 0) {
            return [
                'success' => false,
                'message' => 'Не удалось удалить выбранные заявки.',
                'failed' => $failed,
            ];
        }

        $message = $deleted === 1
            ? 'Удалена 1 заявка.'
            : 'Удалено заявок: ' . $deleted . '.';

        if ($failed !== []) {
            $message .= ' Не удалось удалить: ' . implode(', ', $failed) . '.';
        }

        return [
            'success' => true,
            'deleted' => $deleted,
            'failed' => $failed,
            'message' => $message,
        ];
    }

    /**
     * Удаляет заявку с вложениями и записью в аудите.
     *
     * @throws \Throwable
     */
    protected function deleteTaskById(int $taskId): void
    {
        $model = $this->findModel($taskId);
        $transaction = Yii::$app->db->beginTransaction();
        try {
            foreach ($model->getAllAttachments() as $attachment) {
                $model->removeAttachment($attachment->id);
                $attachment->delete();
            }
            if (!$model->delete()) {
                throw new \RuntimeException('Не удалось удалить заявку.');
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        AuditLog::log('task.delete', 'task', $taskId, 'success');
    }

    /**
     * Удаление вложения из задачи
     * Удаляет файл из файловой системы и запись из базы данных
     * 
     * @param int $taskId ID задачи
     * @param int $attachmentId ID вложения
     * @return \yii\web\Response
     */
    public function actionDeleteAttachment($taskId, $attachmentId)
    {
        $model = $this->findModel($taskId);
        if (!$this->canUserAccessTask($model)) {
            throw new \yii\web\ForbiddenHttpException('Нет доступа к этой заявке.');
        }
        $isLinked = TaskAttachments::find()
            ->where([
                'task_id' => (int) $model->id,
                'attachment_id' => (int) $attachmentId,
            ])
            ->exists();
        if (!$isLinked) {
            throw new NotFoundHttpException('Вложение не найдено.');
        }
        $attachment = DeskAttachments::findOne((int) $attachmentId);
        if (!$attachment) {
            throw new NotFoundHttpException('Вложение не найдено.');
        }

        $model->removeAttachment((int) $attachmentId);
        $model->save(false);
        $attachment->delete();
        AuditLog::log('attachment.delete', 'attachment', (int) $attachmentId, 'success', ['task_id' => (int) $model->id]);
        Yii::$app->session->setFlash('success', 'Вложение успешно удалено.');

        return $this->redirect(['view', 'id' => $taskId]);
    }

    /**
     * Проверка доступа к заявке: автор, исполнитель или администратор.
     * @param Tasks $task
     * @return bool
     */
    private function canUserAccessTask($task)
    {
        if (Yii::$app->user->isGuest) {
            return false;
        }
        $userId = (int) Yii::$app->user->id;
        if ($task->requester_id == $userId || $task->executor_id == $userId) {
            return true;
        }
        $identity = Yii::$app->user->identity;
        return $identity && ($identity->isAdministrator() || $identity->isOperator());
    }

    /**
     * Комментарий исполнителя в заявке — только сотрудник техподдержки (роли admin/operator).
     */
    private function canUserEditExecutorComment(): bool
    {
        if (Yii::$app->user->isGuest) {
            return false;
        }

        return Users::canBeTaskExecutor((int) Yii::$app->user->id);
    }

    /**
     * Возвращает заявку, к которой привязано вложение, или null.
     * @param int $attachmentId
     * @return Tasks|null
     */
    private function getTaskByAttachmentId($attachmentId)
    {
        $link = TaskAttachments::find()
            ->where(['attachment_id' => (int) $attachmentId])
            ->with('task')
            ->one();
        return $link ? $link->task : null;
    }

    /**
     * Проверка доступа к вложению заявки или внутренней задачи.
     */
    private function canAccessAttachment(int $attachmentId): bool
    {
        $task = $this->getTaskByAttachmentId($attachmentId);
        if ($task && $this->canUserAccessTask($task)) {
            return true;
        }

        $workLink = WorkTaskAttachments::find()
            ->where(['attachment_id' => $attachmentId])
            ->one();
        if ($workLink === null) {
            return false;
        }

        $workTask = WorkTask::findOne((int) $workLink->work_task_id);
        if ($workTask === null || $workTask->is_deleted) {
            return false;
        }

        $user = Yii::$app->user->identity;

        return $user && (new WorkTaskService())->canAccess($workTask);
    }

    /**
     * Скачивание вложения. Доступ только при наличии прав на заявку.
     * @param int $attachmentId ID вложения
     * @return \yii\web\Response
     */
    public function actionDownloadAttachment($attachmentId)
    {
        $attachment = DeskAttachments::findOne($attachmentId);
        if (!$attachment || !$attachment->fileExists()) {
            throw new NotFoundHttpException('Файл не найден.');
        }
        if (!$this->canAccessAttachment((int) $attachmentId)) {
            throw new \yii\web\ForbiddenHttpException('Нет доступа к этому вложению.');
        }
        $safeName = $this->sanitizeContentDispositionFilename((string) $attachment->original_name);
        $response = Yii::$app->response;
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response->sendFile($attachment->getFullPath(), $safeName);
    }

    /**
     * Предпросмотр файла в браузере. SVG и опасные типы — только скачивание.
     * Доступ только при наличии прав на заявку.
     * @param int $id ID вложения
     * @return \yii\web\Response
     */
    public function actionPreview($id)
    {
        $attachment = DeskAttachments::findOne($id);
        if (!$attachment || !$attachment->fileExists()) {
            throw new NotFoundHttpException('Файл не найден.');
        }
        if (!$this->canAccessAttachment((int) $id)) {
            throw new \yii\web\ForbiddenHttpException('Нет доступа к этому вложению.');
        }
        $extension = strtolower((string) $attachment->file_extension);
        $dangerousInline = ['svg'];
        $forceDownload = in_array($extension, $dangerousInline, true);
        $mimeTypes = [
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'bmp' => 'image/bmp',
            'svg' => 'image/svg+xml',
        ];
        $mimeType = $mimeTypes[$extension] ?? 'application/octet-stream';
        $safeName = $this->sanitizeContentDispositionFilename((string) $attachment->original_name);
        $response = Yii::$app->response;
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($forceDownload) {
            $response->headers->set('Content-Disposition', 'attachment; filename="' . $safeName . '"');
            return $response->sendFile($attachment->getFullPath(), $safeName);
        }
        $response->headers->set('Content-Disposition', 'inline; filename="' . $safeName . '"');
        return $response->sendFile($attachment->getFullPath(), $safeName, ['inline' => true]);
    }

    /**
     * Скачивание файла вложения. Доступ только при наличии прав на заявку.
     * @param int $id ID вложения
     * @return \yii\web\Response
     */
    public function actionDownload($id)
    {
        $attachment = DeskAttachments::findOne($id);
        if (!$attachment || !$attachment->fileExists()) {
            throw new NotFoundHttpException('Файл не найден.');
        }
        if (!$this->canAccessAttachment((int) $id)) {
            throw new \yii\web\ForbiddenHttpException('Нет доступа к этому вложению.');
        }
        $safeName = $this->sanitizeContentDispositionFilename((string) $attachment->original_name);
        $response = Yii::$app->response;
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response->sendFile($attachment->getFullPath(), $safeName);
    }

    /**
     * Изменение статуса задачи через AJAX
     * Обновляет статус задачи и возвращает результат в формате JSON
     * 
     * @param int $id ID задачи
     * @return array JSON ответ с результатом операции
     */
    public function actionChangeStatus($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        return [
            'success' => false,
            'message' => 'Статус заявки изменяется автоматически при работе с задачей в разделе «Задачи».',
        ];
    }

    /**
     * Назначение исполнителя задаче через AJAX
     * Обновляет исполнителя задачи и возвращает результат в формате JSON
     * 
     * @param int $id ID задачи
     * @return array JSON ответ с результатом операции
     */
    public function actionAssignExecutor($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        try {
            $user = Yii::$app->user->identity;
            if (!$user || !$user->isAdministrator()) {
                return [
                    'success' => false,
                    'message' => 'Назначить исполнителя может только руководитель отдела.',
                ];
            }

            $model = $this->findModel($id);
            if (!$this->canUserAccessTask($model)) {
                return ['success' => false, 'message' => 'Нет доступа к этой заявке.'];
            }

            if ($model->hasAssignedExecutor()) {
                return [
                    'success' => false,
                    'message' => 'Исполнитель уже назначен. Изменить его можно только в разделе «Задачи».',
                ];
            }

            if (!$this->request->isPost) {
                return ['success' => false, 'message' => 'Некорректный запрос.'];
            }

            $executorId = $this->request->post('executor_id');
            if ($executorId === '' || $executorId === null) {
                return [
                    'success' => false,
                    'message' => 'Выберите исполнителя из списка.',
                ];
            }

            $executor = Users::findOne($executorId);
            if (!$executor) {
                return [
                    'success' => false,
                    'message' => 'Исполнитель не найден.',
                ];
            }
            if (!Users::canBeTaskExecutor((int) $executorId)) {
                return [
                    'success' => false,
                    'message' => 'Исполнителем может быть только сотрудник технической поддержки.',
                ];
            }

            $oldExecutor = $model->executor_id;
            $oldStatusId = $model->status_id;
            $model->executor_id = (int) $executorId;
            $model->updated_at = date('Y-m-d H:i:s');

            $assignedStatusId = DicTaskStatus::getExecutorAssignedStatusId();
            if ($assignedStatusId !== null) {
                $model->status_id = $assignedStatusId;
            }

            if ($model->save(false)) {
                TaskHistory::log($model->id, 'executor_id', (string) $oldExecutor, (string) $model->executor_id);
                if ($assignedStatusId !== null && (int) $oldStatusId !== (int) $model->status_id) {
                    TaskHistory::log(
                        $model->id,
                        'status_id',
                        (string) $oldStatusId,
                        (string) $model->status_id,
                        'Статус при назначении исполнителя'
                    );
                }
                AuditLog::log('task.assign_executor', 'task', $model->id, 'success', ['executor_id' => $model->executor_id]);

                try {
                    (new WorkTaskService())->syncExecutorFromRequestToWorkTask($model);
                } catch (\Throwable $e) {
                    Yii::error(
                        'Синхронизация исполнителя с задачей по заявке #' . $model->id . ': ' . $e->getMessage(),
                        'tasks'
                    );
                }

                return [
                    'success' => true,
                    'message' => 'Исполнитель успешно назначен.',
                    'executor_name' => $executor->full_name,
                    'executor_locked' => true,
                ];
            }

            return [
                'success' => false,
                'message' => 'Ошибка при назначении исполнителя.',
            ];
        } catch (\Throwable $e) {
            Yii::error('TasksController::actionAssignExecutor: ' . $e->getMessage(), 'tasks');
            return [
                'success' => false,
                'message' => 'Внутренняя ошибка сервера.',
            ];
        }
    }

    /**
     * Обновление комментария задачи через AJAX
     * Сохраняет новый комментарий и возвращает результат в формате JSON
     * 
     * @param int $id ID задачи
     * @return array JSON ответ с результатом операции
     */
    public function actionUpdateComment($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        try {
            $model = $this->findModel($id);
            if (!$this->canUserAccessTask($model)) {
                return ['success' => false, 'message' => 'Нет доступа к этой заявке.'];
            }
            if (!$this->canUserEditExecutorComment()) {
                return [
                    'success' => false,
                    'message' => 'Комментарий исполнителя может изменять только сотрудник технической поддержки.',
                ];
            }
            if ($this->request->isPost) {
            $comment = $this->request->post('comment');
            $oldComment = $model->comment;
            $model->comment = $comment;
            $model->updated_at = date('Y-m-d H:i:s');
            if ($model->save(false)) {
                TaskHistory::log($model->id, 'comment', $oldComment, $comment);
                AuditLog::log('task.update_comment', 'task', $model->id, 'success');
                return [
                    'success' => true,
                    'message' => 'Комментарий успешно обновлен.'
                ];
            }
            }
            
            return [
                'success' => false,
                'message' => 'Ошибка при обновлении комментария.'
            ];
        } catch (\Throwable $e) {
            Yii::error('TasksController::actionUpdateComment: ' . $e->getMessage(), 'tasks');
            return [
                'success' => false,
                'message' => 'Внутренняя ошибка сервера.',
            ];
        }
    }

    /**
     * Находит модель Tasks по значению первичного ключа.
     * Если модель не найдена, будет выброшено исключение 404 HTTP.
     * @param int $id
     * @return Tasks загруженная модель
     * @throws NotFoundHttpException если модель не найдена
     */
    protected function findModel($id)
    {
        if (($model = Tasks::findOne($id)) !== null) {
            return $model;
        }

        throw new NotFoundHttpException('Запрашиваемая страница не найдена.');
    }

    /**
     * Получить список пользователей для выпадающего списка
     * Возвращает массив с ID пользователей в качестве ключей и ФИО в качестве значений
     * 
     * @return array Массив пользователей [id => full_name]
     */
    public function getUsersList()
    {
        return Users::find()
            ->select(['full_name', 'id'])
            ->indexBy('id')
            ->column();
    }

    /**
     * Получить список статусов для выпадающего списка
     * Возвращает массив всех возможных статусов задач
     * 
     * @return array Массив статусов [id => название]
     */
    public function getStatusList()
    {
        return DicTaskStatus::getStatusList();
    }

    /**
     * Отображает страницу статистики заявок
     * Показывает диаграммы количества заявок по пользователям и завершенных заявок по исполнителям
     * 
     * @return string HTML страницы статистики
     */
    public function actionStatistics()
    {
        $dateFrom = $this->request->get('date_from');
        $dateTo = $this->request->get('date_to');

        if ($this->request->get('tab') === 'movements') {
            $params = ['movement-history'];
            if ($dateFrom) {
                $params['date_from'] = $dateFrom;
            }
            if ($dateTo) {
                $params['date_to'] = $dateTo;
            }

            return $this->redirect($params);
        }

        $report = (new TaskStatisticsService($dateFrom, $dateTo))->buildReport();

        return $this->render('statistics', [
            'report' => $report,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ]);
    }

    /**
     * История перемещений техники.
     */
    public function actionMovementHistory()
    {
        [$dateFrom, $dateTo] = $this->resolveMovementHistoryPeriod(
            $this->request->get('date_from'),
            $this->request->get('date_to')
        );
        $report = (new TaskStatisticsService($dateFrom, $dateTo))->buildMovementHistoryReport();

        return $this->render('movement-history', [
            'report' => $report,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ]);
    }

    /**
     * JSON для AG Grid на странице истории перемещений техники.
     */
    public function actionMovementHistoryGetGridData()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        [$dateFrom, $dateTo] = $this->resolveMovementHistoryPeriod(
            $this->request->get('date_from'),
            $this->request->get('date_to')
        );
        $report = (new TaskStatisticsService($dateFrom, $dateTo))->buildMovementHistoryReport();
        $data = $report['movements'] ?? [];

        return ['success' => true, 'data' => $data, 'total' => count($data)];
    }

    /**
     * JSON для AG Grid на странице статистики: таблица «по пользователям» или «по исполнителям».
     * @param string $type 'user' | 'executor'
     */
    public function actionStatisticsGetGridData($type = 'executor')
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $report = (new TaskStatisticsService(
            $this->request->get('date_from'),
            $this->request->get('date_to')
        ))->buildReport();

        if ($type === 'requester' || $type === 'user') {
            $data = $report['requesters'];

            return ['success' => true, 'data' => $data, 'total' => count($data)];
        }

        if ($type === 'movement') {
            $data = $report['movements'] ?? [];

            return ['success' => true, 'data' => $data, 'total' => count($data)];
        }

        return ['success' => true, 'data' => $report['executors'], 'total' => count($report['executors'])];
    }

    /**
     * API endpoint для получения данных заявок в формате JSON для AG Grid
     * Возвращает все заявки с полной информацией для отображения в таблице AG Grid
     * 
     * @return array JSON массив с данными заявок
     */
    public function actionGetGridData()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        try {
            $searchModel = new TasksSearch();
            $dataProvider = $searchModel->search($this->request->queryParams);
            $dataProvider->pagination = false;
            $data = $this->serializeTasksForGrid($dataProvider->models);

            return [
                'success' => true,
                'data' => $data,
                'total' => count($data),
            ];
        } catch (\Throwable $e) {
            Yii::error('TasksController::actionGetGridData: ' . $e->getMessage(), 'tasks');
            return [
                'success' => false,
                'error' => 'Внутренняя ошибка сервера.',
                'message' => 'Внутренняя ошибка сервера.',
                'data' => [],
                'total' => 0,
            ];
        }
    }

    /**
     * Лёгкая проверка изменений заявок для фонового обновления грида.
     */
    public function actionPollChanges()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        try {
            $searchModel = new TasksSearch();
            $dataProvider = $searchModel->search($this->request->queryParams);

            $fastVersion = $this->computeTasksFastPollVersion($dataProvider->query);
            $clientVersion = trim((string) $this->request->get('version', ''));
            if ($clientVersion === '') {
                $clientVersion = trim((string) $this->request->get('clientVersion', ''));
            }

            if ($clientVersion !== '' && hash_equals($clientVersion, $fastVersion)) {
                return [
                    'success' => true,
                    'changed' => false,
                    'version' => $fastVersion,
                ];
            }

            $dataProvider->pagination = false;
            $models = $dataProvider->models;

            return [
                'success' => true,
                'changed' => true,
                'version' => $fastVersion,
                'data' => $this->serializeTasksForGrid($models),
                'total' => count($models),
            ];
        } catch (\Throwable $e) {
            Yii::error('TasksController::actionPollChanges: ' . $e->getMessage(), 'tasks');
            return [
                'success' => false,
                'changed' => false,
                'message' => 'Внутренняя ошибка сервера.',
            ];
        }
    }

    /**
     * Вычисляет быструю версию выборки заявок на уровне SQL-агрегатов без гидрации моделей и связей.
     *
     * @param \yii\db\ActiveQuery $baseQuery
     */
    private function computeTasksFastPollVersion($baseQuery): string
    {
        $fastQuery = clone $baseQuery;
        $fastQuery->with = [];
        $fastQuery->orderBy(null)->limit(null)->offset(null);

        $taskAgg = $fastQuery
            ->select([
                'cnt' => new Expression('COUNT(tasks.id)'),
                'max_updated' => new Expression("COALESCE(MAX(tasks.updated_at)::text, '')"),
                'max_id' => new Expression('COALESCE(MAX(tasks.id), 0)'),
                'status_sum' => new Expression('COALESCE(SUM(tasks.status_id), 0)'),
                'exec_sum' => new Expression('COALESCE(SUM(COALESCE(tasks.executor_id, 0)), 0)'),
            ])
            ->createCommand()
            ->queryOne();

        $workTaskAgg = (new Query())
            ->select([
                'cnt' => new Expression('COUNT(*)'),
                'max_updated' => new Expression("COALESCE(MAX(updated_at)::text, '')"),
                'max_status_changed' => new Expression("COALESCE(MAX(status_changed_at)::text, '')"),
                'max_id' => new Expression('COALESCE(MAX(id), 0)'),
                'status_sum' => new Expression('COALESCE(SUM(status_id), 0)'),
            ])
            ->from(WorkTask::tableName())
            ->where(['is_deleted' => false])
            ->andWhere(['not', ['request_task_id' => null]])
            ->one();

        $workExecAgg = (new Query())
            ->select([
                'cnt' => new Expression('COUNT(*)'),
                'max_id' => new Expression('COALESCE(MAX(id), 0)'),
                'user_sum' => new Expression('COALESCE(SUM(user_id), 0)'),
            ])
            ->from(WorkTaskExecutor::tableName())
            ->one();

        return hash('sha256', implode('|', [
            'tasks_fast_v1',
            (int) ($taskAgg['cnt'] ?? 0),
            (string) ($taskAgg['max_updated'] ?? ''),
            (int) ($taskAgg['max_id'] ?? 0),
            (int) ($taskAgg['status_sum'] ?? 0),
            (int) ($taskAgg['exec_sum'] ?? 0),
            (int) ($workTaskAgg['cnt'] ?? 0),
            (string) ($workTaskAgg['max_updated'] ?? ''),
            (string) ($workTaskAgg['max_status_changed'] ?? ''),
            (int) ($workTaskAgg['max_id'] ?? 0),
            (int) ($workTaskAgg['status_sum'] ?? 0),
            (int) ($workExecAgg['cnt'] ?? 0),
            (int) ($workExecAgg['max_id'] ?? 0),
            (int) ($workExecAgg['user_sum'] ?? 0),
        ]));
    }

    /**
     * @param Tasks[] $models
     * @return array<int, array<string, mixed>>
     */
    private function serializeTasksForGrid(array $models): array
    {
        $data = [];

        foreach ($models as $model) {
            $data[] = [
                'id' => $model->id,
                'description' => $model->description,
                'status_id' => $model->status_id,
                'status_name' => $model->status ? $model->status->status_name : '',
                'status_code' => $model->status ? (string) $model->status->status_code : '',
                'user_id' => $model->requester_id,
                'user_name' => $model->requester ? $model->requester->full_name : '',
                'executor_id' => $model->executor_id,
                'executor_names' => $model->getDisplayExecutorNames(),
                'executor_name' => $model->getDisplayExecutorNamesString(),
                'date' => $model->created_at ? Yii::$app->formatter->asDatetime($model->created_at, 'php:d.m.Y H:i') : '',
                'last_time_update' => $model->updated_at ? Yii::$app->formatter->asDatetime($model->updated_at, 'php:d.m.Y H:i') : '',
                'comment' => $model->comment,
                'request_category' => $model->request_category,
                'request_category_label' => ($model->request_category && isset(Tasks::requestCategoryLabels()[$model->request_category]))
                    ? Tasks::requestCategoryLabels()[$model->request_category]
                    : (Tasks::requestCategoryLabels()[Tasks::CATEGORY_GENERAL] ?? 'Общая заявка'),
                'attachments' => array_map(function ($attachment) {
                    return [
                        'id' => $attachment->id,
                        'name' => $attachment->original_name,
                        'icon' => $attachment->getFileIcon(),
                        'is_previewable' => $attachment->isImageOrScan(),
                        'preview_url' => $attachment->getPreviewUrl(),
                        'download_url' => $attachment->getDownloadUrl(),
                    ];
                }, $model->getAllAttachments()),
            ];
        }

        return $data;
    }

    /**
     * Экспорт статистики по пользователям в Excel
     * Создает Excel файл с таблицей количества заявок по каждому пользователю
     * 
     * @return void Отправляет файл на скачивание
     */
    public function actionExportUserStats()
    {
        $userStats = Tasks::find()
            ->select(['requester_id', 'COUNT(*) as count'])
            ->groupBy('requester_id')
            ->with('requester')
            ->asArray()
            ->all();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Статистика по пользователям');

        /** Устанавливаем заголовки таблицы */
        $sheet->setCellValue('A1', 'Пользователь');
        $sheet->setCellValue('B1', 'Количество заявок');
        $sheet->setCellValue('C1', 'Процент от общего количества');

        /** Применяем стили к заголовкам */
        $headerStyle = [
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'E3F2FD']
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000']
                ]
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER
            ]
        ];
        $sheet->getStyle('A1:C1')->applyFromArray($headerStyle);

        /** Подсчитываем общее количество заявок для расчета процентов */
        $totalTasks = array_sum(array_column($userStats, 'count'));

        $row = 2;
        foreach ($userStats as $stat) {
            $user = Users::findOne($stat['requester_id']);
            $percentage = $totalTasks > 0 ? round(($stat['count'] / $totalTasks) * 100, 2) : 0;

            $userName = $this->sanitizeSpreadsheetCell($user ? (string) $user->full_name : 'Неизвестный пользователь');
            $sheet->setCellValueExplicit('A' . $row, $userName, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B' . $row, (string) (int) $stat['count'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('C' . $row, $this->sanitizeSpreadsheetCell($percentage . '%'), DataType::TYPE_STRING);
            $row++;
        }

        // Автоширина колонок
        foreach (range('A', 'C') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Стили для данных
        $dataStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000']
                ]
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER
            ]
        ];
        $sheet->getStyle('A2:C' . ($row - 1))->applyFromArray($dataStyle);

        $filename = 'Статистика_по_пользователям_' . date('Y-m-d_H-i-s') . '.xlsx';
        
        $writer = new Xlsx($spreadsheet);
        
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer->save('php://output');
        exit;
    }

    /**
     * Экспорт статистики по исполнителям в Excel
     * Создает Excel файл с таблицей завершенных заявок по каждому исполнителю
     * 
     * @return void Отправляет файл на скачивание
     */
    public function actionExportExecutorStats()
    {
        $resolvedId = (int) (DicTaskStatus::find()->where(['status_code' => 'resolved'])->select('id')->scalar() ?: DicTaskStatus::find()->where(['status_code' => 'closed'])->select('id')->scalar());
        $executorStats = Tasks::find()
            ->select(['executor_id', 'COUNT(*) as count'])
            ->where(['status_id' => $resolvedId])
            ->andWhere(['not', ['executor_id' => null]])
            ->groupBy('executor_id')
            ->with('executor')
            ->asArray()
            ->all();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Статистика по исполнителям');

        // Заголовки
        $sheet->setCellValue('A1', 'Исполнитель');
        $sheet->setCellValue('B1', 'Количество завершенных заявок');
        $sheet->setCellValue('C1', 'Процент от общего количества');

        // Стили для заголовков
        $headerStyle = [
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'E8F5E8']
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000']
                ]
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER
            ]
        ];
        $sheet->getStyle('A1:C1')->applyFromArray($headerStyle);

        // Подсчитываем общее количество завершенных заявок
        $totalCompletedTasks = array_sum(array_column($executorStats, 'count'));

        // Данные
        $row = 2;
        foreach ($executorStats as $stat) {
            $executor = Users::findOne($stat['executor_id']);
            $percentage = $totalCompletedTasks > 0 ? round(($stat['count'] / $totalCompletedTasks) * 100, 2) : 0;

            $executorName = $this->sanitizeSpreadsheetCell($executor ? (string) $executor->full_name : 'Неизвестный исполнитель');
            $sheet->setCellValueExplicit('A' . $row, $executorName, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B' . $row, (string) (int) $stat['count'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('C' . $row, $this->sanitizeSpreadsheetCell($percentage . '%'), DataType::TYPE_STRING);
            $row++;
        }

        // Автоширина колонок
        foreach (range('A', 'C') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Стили для данных
        $dataStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000']
                ]
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER
            ]
        ];
        $sheet->getStyle('A2:C' . ($row - 1))->applyFromArray($dataStyle);

        $filename = 'Статистика_по_исполнителям_' . date('Y-m-d_H-i-s') . '.xlsx';
        
        $writer = new Xlsx($spreadsheet);
        
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer->save('php://output');
        exit;
    }

    /**
     * Данные отчёта «Статистика по пользователям» для экспорта в HTML/PDF
     * @return array
     */
    private function getReportDataUserStats()
    {
        $userStats = Tasks::find()
            ->select(['requester_id', 'COUNT(*) as count'])
            ->groupBy('requester_id')
            ->with('requester')
            ->asArray()
            ->all();

        $totalTasks = array_sum(array_column($userStats, 'count'));
        $rows = [];
        foreach ($userStats as $stat) {
            $user = Users::findOne($stat['requester_id']);
            $percentage = $totalTasks > 0 ? round(($stat['count'] / $totalTasks) * 100, 2) : 0;
            $rows[] = [
                'name' => $user ? $user->full_name : 'Неизвестный пользователь',
                'count' => (int) $stat['count'],
                'percentage' => $percentage,
            ];
        }

        return [
            'reportTitle' => 'Статистика заявок по пользователям',
            'column1Label' => 'Пользователь',
            'column2Label' => 'Количество заявок',
            'column3Label' => 'Процент от общего количества',
            'rows' => $rows,
            'totalLabel' => 'Общее количество заявок',
            'totalValue' => $totalTasks,
        ];
    }

    /**
     * Данные отчёта «Статистика по исполнителям» для экспорта в HTML/PDF
     * @return array
     */
    private function getReportDataExecutorStats()
    {
        $resolvedId = (int) (DicTaskStatus::find()->where(['status_code' => 'resolved'])->select('id')->scalar()
            ?: DicTaskStatus::find()->where(['status_code' => 'closed'])->select('id')->scalar());
        $executorStats = Tasks::find()
            ->select(['executor_id', 'COUNT(*) as count'])
            ->where(['status_id' => $resolvedId])
            ->andWhere(['not', ['executor_id' => null]])
            ->groupBy('executor_id')
            ->with('executor')
            ->asArray()
            ->all();

        $totalCompletedTasks = array_sum(array_column($executorStats, 'count'));
        $rows = [];
        foreach ($executorStats as $stat) {
            $executor = Users::findOne($stat['executor_id']);
            $percentage = $totalCompletedTasks > 0 ? round(($stat['count'] / $totalCompletedTasks) * 100, 2) : 0;
            $rows[] = [
                'name' => $executor ? $executor->full_name : 'Неизвестный исполнитель',
                'count' => (int) $stat['count'],
                'percentage' => $percentage,
            ];
        }

        return [
            'reportTitle' => 'Статистика завершённых заявок по исполнителям',
            'column1Label' => 'Исполнитель',
            'column2Label' => 'Количество завершённых заявок',
            'column3Label' => 'Процент от общего количества',
            'rows' => $rows,
            'totalLabel' => 'Общее количество завершённых заявок',
            'totalValue' => $totalCompletedTasks,
        ];
    }

    /**
     * Экспорт статистики по пользователям в HTML (для просмотра в браузере)
     * @return string
     */
    public function actionExportUserStatsHtml()
    {
        $data = $this->getReportDataUserStats();
        Yii::$app->response->format = Response::FORMAT_HTML;
        Yii::$app->response->headers->set('Content-Disposition', 'inline; filename="' . 'Статистика_по_пользователям_' . date('Y-m-d_H-i-s') . '.html"');
        return $this->renderPartial('statistics-export-html', array_merge($data, ['forPdf' => false]));
    }

    /**
     * Экспорт статистики по пользователям в PDF
     * @return mixed
     */
    public function actionExportUserStatsPdf()
    {
        $data = $this->getReportDataUserStats();
        $html = $this->renderPartial('statistics-export-html', array_merge($data, ['forPdf' => true]));

        if (class_exists(\Dompdf\Dompdf::class)) {
            $dompdf = new \Dompdf\Dompdf([
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'chroot' => Yii::getAlias('@app/views/tasks'),
            ]);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            $filename = 'Статистика_по_пользователям_' . date('Y-m-d_H-i-s') . '.pdf';
            Yii::$app->response->format = Response::FORMAT_RAW;
            Yii::$app->response->headers->set('Content-Type', 'application/pdf');
            Yii::$app->response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
            return $dompdf->output();
        }

        Yii::$app->response->format = Response::FORMAT_HTML;
        Yii::$app->response->headers->set('Content-Disposition', 'inline; filename="' . 'Статистика_по_пользователям_' . date('Y-m-d_H-i-s') . '.html"');
        return '<p style="padding:12px;background:#fff3cd;margin:12px;">Для сохранения в PDF используйте в браузере: <strong>Печать (Ctrl+P) → Сохранить как PDF</strong>.</p>' . $html;
    }

    /**
     * Экспорт статистики по исполнителям в HTML (для просмотра в браузере)
     * @return string
     */
    public function actionExportExecutorStatsHtml()
    {
        $data = $this->getReportDataExecutorStats();
        Yii::$app->response->format = Response::FORMAT_HTML;
        Yii::$app->response->headers->set('Content-Disposition', 'inline; filename="' . 'Статистика_по_исполнителям_' . date('Y-m-d_H-i-s') . '.html"');
        return $this->renderPartial('statistics-export-html', array_merge($data, ['forPdf' => false]));
    }

    /**
     * Экспорт статистики по исполнителям в PDF
     * @return mixed
     */
    public function actionExportExecutorStatsPdf()
    {
        $data = $this->getReportDataExecutorStats();
        $html = $this->renderPartial('statistics-export-html', array_merge($data, ['forPdf' => true]));

        if (class_exists(\Dompdf\Dompdf::class)) {
            $dompdf = new \Dompdf\Dompdf([
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'chroot' => Yii::getAlias('@app/views/tasks'),
            ]);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            $filename = 'Статистика_по_исполнителям_' . date('Y-m-d_H-i-s') . '.pdf';
            Yii::$app->response->format = Response::FORMAT_RAW;
            Yii::$app->response->headers->set('Content-Type', 'application/pdf');
            Yii::$app->response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
            return $dompdf->output();
        }

        Yii::$app->response->format = Response::FORMAT_HTML;
        Yii::$app->response->headers->set('Content-Disposition', 'inline; filename="' . 'Статистика_по_исполнителям_' . date('Y-m-d_H-i-s') . '.html"');
        return '<p style="padding:12px;background:#fff3cd;margin:12px;">Для сохранения в PDF используйте в браузере: <strong>Печать (Ctrl+P) → Сохранить как PDF</strong>.</p>' . $html;
    }

    /**
     * Получить информацию о технике пользователя (для AG-Grid Detail Panel)
     * Возвращает список всех АРМ (техники), закрепленных за указанным пользователем
     * 
     * @param int $userId ID пользователя
     * @return array JSON ответ с данными о технике
     */
    public function actionGetUserEquipment($userId)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $userId = (int) $userId;
        $currentId = Yii::$app->user->isGuest ? null : (int) Yii::$app->user->id;
        $identity = Yii::$app->user->identity;
        $canAccessOther = $identity && ($identity->isAdministrator() || $identity->isOperator());
        if ($currentId === null || ($userId !== $currentId && !$canAccessOther)) {
            throw new \yii\web\ForbiddenHttpException('Доступ к технике другого пользователя запрещён.');
        }
        try {
            $equipment = Equipment::find()
                ->where(['responsible_user_id' => $userId])
                ->with(['location'])
                ->all();
            
            $data = [];
            if (empty($equipment)) {
                return [
                    'success' => true,
                    'data' => [],
                    'message' => 'У пользователя нет закрепленной техники'
                ];
            }
            
            foreach ($equipment as $eq) {
                $data[] = [
                    'id' => $eq->id,
                    'name' => $eq->name,
                    'location' => $eq->location ? $eq->location->name : 'Не указано',
                    'description' => $eq->description ?: 'Нет описания',
                    'created_at' => $eq->created_at,
                ];
            }
            
            return [
                'success' => true,
                'data' => $data,
                'total' => count($data),
            ];
            
        } catch (\Throwable $e) {
            Yii::error('Ошибка получения техники пользователя: ' . $e->getMessage(), 'equipment');
            return [
                'success' => false,
                'message' => 'Внутренняя ошибка сервера.',
                'data' => [],
            ];
        }
    }

    /**
     * Санитизация имени файла для заголовка Content-Disposition (защита от инъекции заголовков и path traversal).
     */
    private function sanitizeContentDispositionFilename(string $filename): string
    {
        $filename = basename($filename);
        $filename = preg_replace('/[\r\n\x00"\\\\\/]+/', '_', $filename) ?? 'attachment';
        $filename = trim($filename);

        return $filename !== '' ? $filename : 'attachment';
    }

    /**
     * Защита от CSV/Excel formula injection (=, +, -, @, TAB, CR).
     */
    private function sanitizeSpreadsheetCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Создаёт внутреннюю задачу в очереди техподдержки по заявке пользователя.
     */
    /**
     * Извлекает загруженные файлы из POST (в т.ч. при имени Tasks[uploadFiles][]).
     *
     * @return UploadedFile[]
     */
    private function resolveTaskUploadFiles(Tasks $model): array
    {
        $files = UploadedFile::getInstances($model, 'uploadFiles');
        if ($files !== []) {
            return $files;
        }

        $files = UploadedFile::getInstancesByName('Tasks[uploadFiles][]');
        if ($files !== []) {
            return $files;
        }

        $files = UploadedFile::getInstancesByName('Tasks[uploadFiles]');
        if ($files !== []) {
            return $files;
        }

        if (!empty($_FILES['Tasks']['name']['uploadFiles'])) {
            $names = $_FILES['Tasks']['name']['uploadFiles'];
            if (!is_array($names)) {
                $names = [$names];
            }
            $resolved = [];
            foreach (array_keys($names) as $index) {
                $file = UploadedFile::getInstanceByName('Tasks[uploadFiles][' . $index . ']');
                if ($file !== null) {
                    $resolved[] = $file;
                }
            }
            if ($resolved !== []) {
                return $resolved;
            }
        }

        return [];
    }

    /**
     * Период истории перемещений: по умолчанию последние 30 дней, если обе даты не заданы.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveMovementHistoryPeriod($dateFrom, $dateTo): array
    {
        $from = is_string($dateFrom) ? trim($dateFrom) : '';
        $to = is_string($dateTo) ? trim($dateTo) : '';

        if ($from === '' && $to === '') {
            $to = date('Y-m-d');
            $from = date('Y-m-d', strtotime('-30 days'));
        }

        return [$from !== '' ? $from : null, $to !== '' ? $to : null];
    }

    private function ensureLinkedWorkTask(Tasks $request): void
    {
        try {
            $workTask = (new WorkTaskService())->ensureForRequest($request);
            if ($workTask === null) {
                Yii::warning(
                    'Не создана внутренняя задача для заявки #' . $request->id,
                    'work_tasks'
                );
            }
        } catch (\Throwable $e) {
            Yii::error(
                'Ошибка создания внутренней задачи для заявки #' . $request->id . ': ' . $e->getMessage(),
                'work_tasks'
            );
        }
    }
}
