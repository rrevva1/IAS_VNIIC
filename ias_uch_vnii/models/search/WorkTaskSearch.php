<?php

namespace app\models\search;

use app\models\dictionaries\DicWorkTaskStatus;
use app\models\entities\WorkTask;
use app\models\entities\WorkTaskComment;
use app\models\entities\WorkTaskExecutor;
use Yii;
use yii\base\Model;
use yii\data\ActiveDataProvider;
use yii\db\Expression;
use yii\db\Query;

class WorkTaskSearch extends Model
{
    public $filter = 'active';
    public $executor_id;
    public $q;
    /** @var string|null Дата закрытия от (Y-m-d) */
    public $closed_from;
    /** @var string|null Дата закрытия до (Y-m-d) */
    public $closed_to;
    /** @var string Сортировка на вкладке «Закрытые» */
    public $sort = 'closed_desc';

    public const SORT_CLOSED_DESC = 'closed_desc';
    public const SORT_CLOSED_ASC = 'closed_asc';
    public const SORT_CREATED_DESC = 'created_desc';
    public const SORT_CREATED_ASC = 'created_asc';

    public function rules()
    {
        return [
            [['filter', 'q', 'sort', 'closed_from', 'closed_to'], 'string'],
            [['executor_id'], 'integer', 'skipOnEmpty' => true],
            [['sort'], 'in', 'range' => [
                self::SORT_CLOSED_DESC,
                self::SORT_CLOSED_ASC,
                self::SORT_CREATED_DESC,
                self::SORT_CREATED_ASC,
            ], 'skipOnEmpty' => true],
            [['closed_from', 'closed_to'], 'date', 'format' => 'php:Y-m-d', 'skipOnEmpty' => true],
        ];
    }

    /**
     * Читает GET-параметры фильтра (плоские имена полей формы).
     */
    public function applyRequestParams(array $params): void
    {
        if (array_key_exists('filter', $params)) {
            $filter = trim((string) $params['filter']) ?: 'active';
            $this->filter = in_array($filter, ['active', 'done'], true) ? $filter : 'active';
        }
        if (array_key_exists('q', $params)) {
            $this->q = (string) $params['q'];
        }
        if (array_key_exists('executor_id', $params)) {
            $raw = $params['executor_id'];
            $this->executor_id = ($raw === '' || $raw === null) ? null : (int) $raw;
        }
        if (array_key_exists('sort', $params)) {
            $sort = trim((string) $params['sort']);
            $this->sort = $sort !== '' ? $sort : self::SORT_CLOSED_DESC;
        }
        if (array_key_exists('closed_from', $params)) {
            $value = trim((string) $params['closed_from']);
            $this->closed_from = $value !== '' ? $value : null;
        }
        if (array_key_exists('closed_to', $params)) {
            $value = trim((string) $params['closed_to']);
            $this->closed_to = $value !== '' ? $value : null;
        }
    }

    /**
     * @return array<string, string>
     */
    public static function sortLabels(): array
    {
        return [
            self::SORT_CLOSED_DESC => 'Сначала недавно закрытые',
            self::SORT_CLOSED_ASC => 'Сначала давно закрытые',
            self::SORT_CREATED_DESC => 'Сначала недавно созданные',
            self::SORT_CREATED_ASC => 'Сначала давно созданные',
        ];
    }

    public function search(array $params): ActiveDataProvider
    {
        $query = WorkTask::find()
            ->alias('wt')
            ->where(['wt.is_deleted' => false])
            ->with(['status', 'executor', 'executors', 'creator', 'requestTask.requester']);

        $dataProvider = new ActiveDataProvider([
            'query' => $query,
            'pagination' => ['pageSize' => 25],
            'sort' => [
                'defaultOrder' => ['updated_at' => SORT_DESC],
                'attributes' => [
                    'id',
                    'title',
                    'updated_at',
                    'created_at',
                ],
            ],
        ]);

        $this->applyRequestParams($params);
        $this->validate();

        if ($this->executor_id !== null) {
            $this->applyExecutorFilter($query, (int) $this->executor_id);
        }

        $q = trim((string) $this->q);
        if ($q !== '') {
            $query->andWhere([
                'or',
                ['ilike', 'wt.title', $q],
                ['ilike', 'wt.description', $q],
            ]);
        }

        $this->applyStatusFilter($query);

        return $dataProvider;
    }

    /**
     * Базовый отфильтрованный запрос доски задач (без eager loading, сортировки и лимита).
     *
     * @return \yii\db\ActiveQuery
     */
    private function createBoardFilteredQuery(array $params)
    {
        $query = WorkTask::find()
            ->alias('wt')
            ->where(['wt.is_deleted' => false]);

        $this->applyRequestParams($params);
        if (!$this->validate()) {
            $this->filter = 'active';
        }

        if ($this->executor_id !== null) {
            $this->applyExecutorFilter($query, (int) $this->executor_id);
        }

        $q = trim((string) $this->q);
        if ($q !== '') {
            $query->andWhere([
                'or',
                ['ilike', 'wt.title', $q],
                ['ilike', 'wt.description', $q],
            ]);
        }

        $this->applyStatusFilter($query);
        $this->applyClosedPeriodFilter($query);

        return $query;
    }

    /**
     * Быстрая версия состояния доски через SQL-агрегаты по work_tasks, work_task_comments и work_task_executors.
     *
     * @return array{version: string, pending_review_count: int}
     */
    public function computeBoardFastPollState(array $params, bool $isManager, bool $hasCommentsTable): array
    {
        $query = $this->createBoardFilteredQuery($params);
        $filter = $this->filter ?: 'active';

        $select = [
            'cnt' => new Expression('COUNT(wt.id)'),
            'max_updated' => new Expression("COALESCE(MAX(wt.updated_at)::text, '')"),
            'max_status_changed' => new Expression("COALESCE(MAX(wt.status_changed_at)::text, '')"),
            'max_confirmed' => new Expression("COALESCE(MAX(wt.confirmed_at)::text, '')"),
            'max_submitted' => new Expression("COALESCE(MAX(wt.submitted_at)::text, '')"),
            'max_id' => new Expression('COALESCE(MAX(wt.id), 0)'),
            'status_sum' => new Expression('COALESCE(SUM(wt.status_id), 0)'),
        ];

        $pendingId = null;
        if ($isManager && $filter === 'active') {
            $pendingId = DicWorkTaskStatus::resolveIdByCode(DicWorkTaskStatus::CODE_PENDING_REVIEW);
            if ($pendingId !== null) {
                $select['pending_review_count'] = new Expression(
                    'COALESCE(SUM(CASE WHEN wt.status_id = :poll_pending_status_id THEN 1 ELSE 0 END), 0)'
                );
                $query->addParams([':poll_pending_status_id' => $pendingId]);
            }
        }

        $wtAgg = $query
            ->select($select)
            ->orderBy(null)
            ->limit(null)
            ->offset(null)
            ->createCommand()
            ->queryOne();

        $pendingReviewCount = ($isManager && $filter === 'active' && $pendingId !== null)
            ? (int) ($wtAgg['pending_review_count'] ?? 0)
            : 0;

        $execAgg = (new Query())
            ->select([
                'cnt' => new Expression('COUNT(*)'),
                'max_id' => new Expression('COALESCE(MAX(id), 0)'),
                'max_created' => new Expression("COALESCE(MAX(created_at)::text, '')"),
                'user_sum' => new Expression('COALESCE(SUM(user_id), 0)'),
            ])
            ->from(WorkTaskExecutor::tableName())
            ->one();

        $commentAgg = $hasCommentsTable
            ? (new Query())
                ->select([
                    'cnt' => new Expression('COUNT(*)'),
                    'max_id' => new Expression('COALESCE(MAX(id), 0)'),
                    'max_created' => new Expression("COALESCE(MAX(created_at)::text, '')"),
                ])
                ->from(WorkTaskComment::tableName())
                ->one()
            : ['cnt' => 0, 'max_id' => 0, 'max_created' => ''];

        $version = hash('sha256', implode('|', [
            'board_fast_v1',
            $filter,
            (string) ($this->sort ?? ''),
            (int) ($wtAgg['cnt'] ?? 0),
            (string) ($wtAgg['max_updated'] ?? ''),
            (string) ($wtAgg['max_status_changed'] ?? ''),
            (string) ($wtAgg['max_confirmed'] ?? ''),
            (string) ($wtAgg['max_submitted'] ?? ''),
            (int) ($wtAgg['max_id'] ?? 0),
            (int) ($wtAgg['status_sum'] ?? 0),
            $pendingReviewCount,
            (int) ($execAgg['cnt'] ?? 0),
            (int) ($execAgg['max_id'] ?? 0),
            (string) ($execAgg['max_created'] ?? ''),
            (int) ($execAgg['user_sum'] ?? 0),
            (int) ($commentAgg['cnt'] ?? 0),
            (int) ($commentAgg['max_id'] ?? 0),
            (string) ($commentAgg['max_created'] ?? ''),
        ]));

        return [
            'version' => $version,
            'pending_review_count' => $pendingReviewCount,
        ];
    }

    /**
     * Задачи для Kanban-доски (без пагинации, сгруппированы по коду статуса).
     *
     * @return array{tasks: WorkTask[], byStatus: array<string, WorkTask[]>}
     */
    public function searchForBoard(array $params): array
    {
        $query = $this->createBoardFilteredQuery($params)
            ->with(['status', 'executor', 'executors', 'creator', 'requestTask.requester']);

        if (($this->filter ?: 'active') === 'done') {
            $query->with([
                'history' => static function ($historyQuery) {
                    $historyQuery
                        ->with(['changedByUser', 'oldStatus', 'newStatus'])
                        ->orderBy(['changed_at' => SORT_ASC, 'id' => SORT_ASC])
                        ->limit(15);
                },
            ]);
        }

        $this->applyBoardSort($query);

        $tasks = $query
            ->limit(200)
            ->all();

        $byStatus = [];
        foreach (DicWorkTaskStatus::TIMELINE_CODES as $code) {
            $byStatus[$code] = [];
        }
        $byStatus[DicWorkTaskStatus::CODE_CANCELLED] = [];

        foreach ($tasks as $task) {
            $code = $task->getStatusCode();
            if ($code === '') {
                continue;
            }
            if (!isset($byStatus[$code])) {
                $byStatus[$code] = [];
            }
            $byStatus[$code][] = $task;
        }

        return ['tasks' => $tasks, 'byStatus' => $byStatus];
    }

    /**
     * Задачи в статусе «Выполнена» (pending_review) с учётом поиска и фильтра исполнителя.
     *
     * @return \yii\db\ActiveQuery
     */
    public function createPendingReviewQuery(array $params)
    {
        $query = WorkTask::find()
            ->alias('wt')
            ->where(['wt.is_deleted' => false]);

        $this->applyRequestParams($params);
        $this->validate();

        $pendingId = DicWorkTaskStatus::resolveIdByCode(DicWorkTaskStatus::CODE_PENDING_REVIEW);
        if ($pendingId === null) {
            $query->andWhere('0=1');

            return $query;
        }

        $query->andWhere(['wt.status_id' => $pendingId]);

        if ($this->executor_id !== null) {
            $this->applyExecutorFilter($query, (int) $this->executor_id);
        }

        $q = trim((string) $this->q);
        if ($q !== '') {
            $query->andWhere([
                'or',
                ['ilike', 'wt.title', $q],
                ['ilike', 'wt.description', $q],
            ]);
        }

        return $query->orderBy(['wt.updated_at' => SORT_ASC, 'wt.id' => SORT_ASC]);
    }

    public function countPendingReview(array $params): int
    {
        return (int) $this->createPendingReviewQuery($params)->count();
    }

    /**
     * Фильтр вкладки: active — нефинальные; done — финальные (закрытые и отменённые).
     *
     * @param \yii\db\ActiveQuery $query
     */
    private function applyStatusFilter($query): void
    {
        $filter = $this->filter ?: 'active';
        if (!in_array($filter, ['active', 'done'], true)) {
            $filter = 'active';
            $this->filter = 'active';
        }

        $finalIds = DicWorkTaskStatus::find()
            ->select('id')
            ->where(['is_final' => true])
            ->column();

        if ($filter === 'done') {
            if ($finalIds !== []) {
                $query->andWhere(['wt.status_id' => $finalIds]);
            }
            return;
        }

        if ($finalIds !== []) {
            $query->andWhere(['not in', 'wt.status_id', $finalIds]);
        }
    }

    /**
     * @param \yii\db\ActiveQuery $query
     */
    private function applyBoardSort($query): void
    {
        $filter = $this->filter ?: 'active';
        if ($filter !== 'done') {
            $query->orderBy(['wt.updated_at' => SORT_DESC, 'wt.id' => SORT_DESC]);

            return;
        }

        $sort = $this->sort ?: self::SORT_CLOSED_DESC;
        if (!isset(self::sortLabels()[$sort])) {
            $sort = self::SORT_CLOSED_DESC;
            $this->sort = $sort;
        }

        if ($sort === self::SORT_CREATED_ASC) {
            $query->orderBy(['wt.created_at' => SORT_ASC, 'wt.id' => SORT_ASC]);

            return;
        }
        if ($sort === self::SORT_CREATED_DESC) {
            $query->orderBy(['wt.created_at' => SORT_DESC, 'wt.id' => SORT_DESC]);

            return;
        }

        $this->ensureClosedStatusJoin($query);

        $closedAtSql = $this->getClosedAtSql();

        $dir = $sort === self::SORT_CLOSED_ASC ? SORT_ASC : SORT_DESC;
        $query->orderBy([$closedAtSql => $dir, 'wt.id' => $dir]);
    }

    /**
     * @param \yii\db\ActiveQuery $query
     */
    private function applyClosedPeriodFilter($query): void
    {
        if (($this->filter ?: 'active') !== 'done') {
            return;
        }

        if ($this->closed_from === null && $this->closed_to === null) {
            return;
        }

        $this->ensureClosedStatusJoin($query);

        $closedAtSql = $this->getClosedAtSql();
        if ($this->closed_from !== null) {
            $query->andWhere(new Expression($closedAtSql . ' >= :closed_from', [
                ':closed_from' => $this->closed_from . ' 00:00:00',
            ]));
        }
        if ($this->closed_to !== null) {
            $query->andWhere(new Expression($closedAtSql . ' <= :closed_to', [
                ':closed_to' => $this->closed_to . ' 23:59:59',
            ]));
        }
    }

    private function getClosedAtSql(): string
    {
        return 'COALESCE('
            . 'CASE WHEN dwt_status.status_code = \'' . DicWorkTaskStatus::CODE_DONE . '\' THEN wt.confirmed_at END, '
            . 'CASE WHEN dwt_status.status_code = \'' . DicWorkTaskStatus::CODE_CANCELLED . '\' THEN wt.status_changed_at END, '
            . 'wt.status_changed_at, '
            . 'wt.updated_at'
            . ')';
    }

    /**
     * Добавляет join к словарю статусов один раз.
     *
     * @param \yii\db\ActiveQuery $query
     */
    private function ensureClosedStatusJoin($query): void
    {
        $joins = $query->join ?? [];
        foreach ($joins as $join) {
            if (!is_array($join) || count($join) < 2) {
                continue;
            }
            $table = $join[1];
            if (is_array($table) && array_key_exists('dwt_status', $table)) {
                return;
            }
            if (is_string($table) && stripos($table, 'dwt_status') !== false) {
                return;
            }
        }

        $query->leftJoin(
            ['dwt_status' => DicWorkTaskStatus::tableName()],
            'dwt_status.id = wt.status_id'
        );
    }

    /**
     * @param \yii\db\ActiveQuery $query
     */
    private function applyExecutorFilter($query, int $executorId): void
    {
        $query->andWhere([
            'or',
            ['wt.executor_id' => $executorId],
            [
                'exists',
                (new Query())
                    ->from(['wte' => WorkTaskExecutor::tableName()])
                    ->where('wte.work_task_id = wt.id')
                    ->andWhere(['wte.user_id' => $executorId]),
            ],
        ]);
    }
}
