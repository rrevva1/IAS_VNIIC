<?php

namespace app\controllers;

use app\components\AuditLog;
use app\components\InventoryLabelService;
use app\components\InventoryService;
use app\models\entities\Equipment;
use app\models\entities\InventoryCampaign;
use app\models\entities\InventoryItem;
use app\models\entities\Location;
use Yii;
use yii\db\Expression;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Контроллер модуля инвентаризации ТС и печати штрихкод-наклеек А4.
 */
class InventoryController extends Controller
{
    private const MAX_PRINT_LABELS = 500;
    private const MAX_LABELS_LIST_LIMIT = 500;

    public function behaviors()
    {
        $adminOnly = ['create', 'close'];

        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'actions' => $adminOnly,
                        'allow' => true,
                        'roles' => ['@'],
                        'matchCallback' => static function (): bool {
                            return Yii::$app->user->identity !== null
                                && Yii::$app->user->identity->isAdministrator();
                        },
                    ],
                    [
                        'actions' => $adminOnly,
                        'allow' => false,
                    ],
                    [
                        'actions' => ['index', 'view', 'scan', 'update-item', 'export-act', 'print-act', 'labels', 'print-labels'],
                        'allow' => true,
                        'roles' => ['@'],
                        'matchCallback' => static function (): bool {
                            return Yii::$app->user->identity !== null
                                && Yii::$app->user->identity->canAccessArm();
                        },
                    ],
                ],
                'denyCallback' => static function (): void {
                    throw new ForbiddenHttpException('Доступ к модулю инвентаризации запрещён.');
                },
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'index' => ['GET'],
                    'view' => ['GET'],
                    'create' => ['POST'],
                    'scan' => ['POST'],
                    'update-item' => ['POST'],
                    'close' => ['POST'],
                    'export-act' => ['GET'],
                    'print-act' => ['GET'],
                    'labels' => ['GET'],
                    'print-labels' => ['GET', 'POST'],
                ],
            ],
        ];
    }

    /**
     * Список кампаний инвентаризации.
     */
    public function actionIndex()
    {
        $campaigns = InventoryCampaign::find()
            ->with(['scopeLocation', 'createdByUser'])
            ->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        $campaignIds = array_map(static function (InventoryCampaign $campaign): int {
            return (int) $campaign->id;
        }, $campaigns);

        $statsMap = $campaignIds !== []
            ? InventoryService::getCampaignStatsBatch($campaignIds)
            : [];

        $locations = $this->getActiveLocations();
        $isAdmin = Yii::$app->user->identity !== null && Yii::$app->user->identity->isAdministrator();

        return $this->render('index', [
            'campaigns' => $campaigns,
            'statsMap' => $statsMap,
            'locations' => $locations,
            'isAdmin' => $isAdmin,
        ]);
    }

    /**
     * Создание новой кампании инвентаризации (только администратор).
     */
    public function actionCreate()
    {
        $post = Yii::$app->request->post();
        $nested = isset($post['InventoryCampaign']) && is_array($post['InventoryCampaign'])
            ? $post['InventoryCampaign']
            : [];

        $merged = array_merge($post, $nested);

        $title = trim((string) ($merged['title'] ?? ''));
        $scopeType = trim((string) ($merged['scope_type'] ?? InventoryCampaign::SCOPE_ALL));
        if (!in_array($scopeType, [InventoryCampaign::SCOPE_ALL, InventoryCampaign::SCOPE_LOCATION], true)) {
            $scopeType = InventoryCampaign::SCOPE_ALL;
        }

        $scopeLocationRaw = $merged['scope_location_id'] ?? null;
        $scopeLocationId = ($scopeLocationRaw !== null && $scopeLocationRaw !== '' && (int) $scopeLocationRaw > 0)
            ? (int) $scopeLocationRaw
            : null;

        if ($title === '') {
            Yii::$app->session->setFlash('error', 'Укажите наименование кампании инвентаризации.');

            return $this->redirect(['index']);
        }

        if ($scopeType === InventoryCampaign::SCOPE_LOCATION && $scopeLocationId === null) {
            Yii::$app->session->setFlash('error', 'Для инвентаризации по помещению необходимо выбрать кабинет.');

            return $this->redirect(['index']);
        }

        $orderDate = trim((string) ($merged['order_date'] ?? ''));
        $data = [
            'title' => $title,
            'scope_type' => $scopeType,
            'scope_location_id' => $scopeType === InventoryCampaign::SCOPE_LOCATION ? $scopeLocationId : null,
            'order_number' => trim((string) ($merged['order_number'] ?? '')) ?: null,
            'order_date' => $orderDate !== '' ? $orderDate : null,
            'notes' => trim((string) ($merged['notes'] ?? '')) ?: null,
        ];

        try {
            $campaign = InventoryService::createCampaign($data, (int) Yii::$app->user->id);
            Yii::$app->session->setFlash(
                'success',
                'Кампания инвентаризации «' . $campaign->title . '» (' . $campaign->code . ') создана.'
            );

            return $this->redirect(['view', 'id' => (int) $campaign->id]);
        } catch (\InvalidArgumentException | \DomainException $e) {
            Yii::$app->session->setFlash('error', $e->getMessage());

            return $this->redirect(['index']);
        } catch (\Throwable $e) {
            Yii::error('Ошибка создания кампании инвентаризации: ' . $e->getMessage(), __METHOD__);
            Yii::$app->session->setFlash('error', 'Не удалось создать кампанию инвентаризации.');

            return $this->redirect(['index']);
        }
    }

    /**
     * Карточка кампании и рабочее место потокового сканирования.
     */
    public function actionView($id, $status = null, $q = null)
    {
        $campaign = $this->findCampaign((int) $id);
        $stats = InventoryService::getCampaignStats((int) $campaign->id);

        $statusLabels = InventoryItem::statusLabels();
        $statusFilter = ($status !== null && array_key_exists((string) $status, $statusLabels))
            ? (string) $status
            : '';
        $searchQuery = trim((string) ($q ?? ''));

        $query = InventoryItem::find()
            ->alias('ii')
            ->with(['equipment', 'expectedLocation', 'actualLocation', 'expectedUser', 'scannedByUser'])
            ->leftJoin(['eq' => Equipment::tableName()], 'eq.id = ii.equipment_id')
            ->where(['ii.campaign_id' => (int) $campaign->id]);

        if ($statusFilter !== '') {
            $query->andWhere(['ii.reconciliation_status' => $statusFilter]);
        }

        if ($searchQuery !== '') {
            $or = [
                'or',
                ['ilike', 'eq.inventory_number', $searchQuery],
                ['ilike', 'eq.serial_number', $searchQuery],
                ['ilike', 'eq.name', $searchQuery],
                ['ilike', 'ii.scanned_code', $searchQuery],
                ['ilike', 'ii.note', $searchQuery],
            ];
            $schema = Equipment::getTableSchema();
            if ($schema !== null && isset($schema->columns['asset_code'])) {
                $or[] = ['ilike', 'eq.asset_code', $searchQuery];
            }
            $query->andWhere($or);
        }

        $query->orderBy([
            new Expression('ii.scanned_at DESC NULLS LAST'),
            'ii.id' => SORT_ASC,
        ]);

        $items = $query->all();
        $locations = $this->getActiveLocations();
        $isAdmin = Yii::$app->user->identity !== null && Yii::$app->user->identity->isAdministrator();

        return $this->render('view', [
            'campaign' => $campaign,
            'stats' => $stats,
            'items' => $items,
            'locations' => $locations,
            'statusFilter' => $statusFilter,
            'searchQuery' => $searchQuery,
            'isAdmin' => $isAdmin,
        ]);
    }

    /**
     * AJAX POST: обработка сканирования USB HID-сканером или ручного ввода кода.
     */
    public function actionScan($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $campaign = $this->findCampaign((int) $id);
        $payload = $this->getRequestPayload();

        $code = trim((string) ($payload['code'] ?? ''));
        if ($code === '') {
            return [
                'success' => false,
                'message' => 'Отсканируйте штрихкод или введите инвентарный / серийный номер.',
            ];
        }

        $rawLocation = $payload['actual_location_id'] ?? null;
        $actualLocationId = ($rawLocation !== null && $rawLocation !== '' && (int) $rawLocation > 0)
            ? (int) $rawLocation
            : null;

        $scanMethod = trim((string) ($payload['scan_method'] ?? 'hid'));
        if (!in_array($scanMethod, ['hid', 'manual', 'camera'], true)) {
            $scanMethod = 'hid';
        }

        $rawNote = trim((string) ($payload['note'] ?? ''));
        $note = $rawNote !== '' ? $rawNote : null;

        try {
            $result = InventoryService::scanCode(
                (int) $campaign->id,
                $code,
                $actualLocationId,
                (int) Yii::$app->user->id,
                $scanMethod,
                $note
            );

            return $this->normalizeActionResult($result, (int) $campaign->id);
        } catch (\InvalidArgumentException | \DomainException $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            Yii::error('Ошибка сканирования инвентаризации #' . $campaign->id . ': ' . $e->getMessage(), __METHOD__);

            return [
                'success' => false,
                'message' => 'Не удалось обработать сканирование. Повторите попытку.',
            ];
        }
    }

    /**
     * AJAX POST: ручное изменение статуса позиции инвентаризации.
     */
    public function actionUpdateItem($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $campaign = $this->findCampaign((int) $id);
        $payload = $this->getRequestPayload();

        $itemId = (int) ($payload['item_id'] ?? 0);
        $status = trim((string) ($payload['status'] ?? ''));

        if ($itemId <= 0 || $status === '') {
            return [
                'success' => false,
                'message' => 'Не указана позиция или новый статус.',
            ];
        }

        $rawLocation = $payload['actual_location_id'] ?? null;
        $actualLocationId = ($rawLocation !== null && $rawLocation !== '' && (int) $rawLocation > 0)
            ? (int) $rawLocation
            : null;

        $note = array_key_exists('note', $payload)
            ? (trim((string) $payload['note']) !== '' ? trim((string) $payload['note']) : null)
            : null;

        try {
            $result = InventoryService::updateItemStatus(
                (int) $campaign->id,
                $itemId,
                $status,
                (int) Yii::$app->user->id,
                $actualLocationId,
                $note
            );

            return $this->normalizeActionResult($result, (int) $campaign->id);
        } catch (\InvalidArgumentException | \DomainException $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            Yii::error('Ошибка обновления позиции инвентаризации #' . $campaign->id . ': ' . $e->getMessage(), __METHOD__);

            return [
                'success' => false,
                'message' => 'Не удалось обновить статус позиции.',
            ];
        }
    }

    /**
     * POST: закрытие кампании инвентаризации (только администратор).
     */
    public function actionClose($id)
    {
        $campaign = $this->findCampaign((int) $id);

        try {
            $result = InventoryService::closeCampaign((int) $campaign->id, (int) Yii::$app->user->id);
            if (is_array($result) && array_key_exists('success', $result) && !$result['success']) {
                $errMessage = !empty($result['message'])
                    ? (string) $result['message']
                    : 'Не удалось закрыть кампанию инвентаризации.';
                Yii::$app->session->setFlash('error', $errMessage);
            } else {
                $message = is_array($result) && !empty($result['message'])
                    ? (string) $result['message']
                    : 'Кампания инвентаризации закрыта. Непроверенные позиции переведены в недостачу.';
                Yii::$app->session->setFlash('success', $message);
            }
        } catch (\InvalidArgumentException | \DomainException $e) {
            Yii::$app->session->setFlash('error', $e->getMessage());
        } catch (\Throwable $e) {
            Yii::error('Ошибка закрытия кампании инвентаризации #' . $campaign->id . ': ' . $e->getMessage(), __METHOD__);
            Yii::$app->session->setFlash('error', 'Не удалось закрыть кампанию инвентаризации.');
        }

        return $this->redirect(['view', 'id' => (int) $campaign->id]);
    }

    /**
     * GET: скачивание XLSX акта расхождений по кампании.
     */
    public function actionExportAct($id)
    {
        $campaign = $this->findCampaign((int) $id);
        $filePath = InventoryService::exportDiscrepancyXlsx($campaign);

        if (!is_string($filePath) || $filePath === '' || !is_file($filePath)) {
            throw new NotFoundHttpException('Не удалось сформировать файл акта инвентаризации.');
        }

        $safeCode = preg_replace('/[^A-Za-z0-9_\-]+/', '_', (string) $campaign->code);
        $safeCode = trim((string) $safeCode, '_') ?: ('campaign_' . (int) $campaign->id);
        $downloadName = 'inventory_act_' . $safeCode . '_' . date('Ymd') . '.xlsx';

        Yii::$app->response->on(Response::EVENT_AFTER_SEND, static function () use ($filePath): void {
            if (is_file($filePath)) {
                @unlink($filePath);
            }
        });

        return Yii::$app->response->sendFile(
            $filePath,
            $downloadName,
            [
                'mimeType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'inline' => false,
            ]
        );
    }

    /**
     * GET: официальная печатная форма сличительной ведомости (акта) инвентаризации (HTML или PDF через Dompdf).
     */
    public function actionPrintAct($id, $format = 'html')
    {
        $format = strtolower(trim((string) $format));
        if (!in_array($format, ['html', 'pdf'], true)) {
            $format = 'html';
        }

        $campaign = $this->findCampaign((int) $id);
        $stats = InventoryService::getCampaignStats((int) $campaign->id);

        $items = InventoryItem::find()
            ->alias('ii')
            ->with(['equipment', 'expectedLocation', 'actualLocation', 'expectedUser', 'scannedByUser'])
            ->leftJoin(['el' => Location::tableName()], 'el.id = ii.expected_location_id')
            ->where(['ii.campaign_id' => (int) $campaign->id])
            ->orderBy([
                'el.name' => SORT_ASC,
                'ii.id' => SORT_ASC,
            ])
            ->all();

        $discrepancyStatuses = [
            InventoryItem::STATUS_SHORTAGE,
            InventoryItem::STATUS_SURPLUS,
            InventoryItem::STATUS_MOVED_LOCATION,
            InventoryItem::STATUS_MOVED_USER,
            InventoryItem::STATUS_FAULTY,
        ];
        $discrepancies = array_values(array_filter(
            $items,
            static fn(InventoryItem $item): bool => in_array((string) $item->reconciliation_status, $discrepancyStatuses, true)
        ));

        $html = $this->renderPartial('print-act', [
            'campaign' => $campaign,
            'stats' => $stats,
            'items' => $items,
            'discrepancies' => $discrepancies,
            'format' => $format,
            'isPdf' => $format === 'pdf',
        ]);

        AuditLog::log('inventory.export_act_pdf', 'inventory', (int) $campaign->id, 'success', [
            'format' => $format,
            'items' => count($items),
        ]);

        if ($format === 'pdf') {
            if (!class_exists(\Dompdf\Dompdf::class)) {
                throw new \RuntimeException('Библиотека Dompdf не установлена.');
            }

            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('isPhpEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');
            $options->set('isHtml5ParserEnabled', true);

            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('A4', 'landscape');
            $dompdf->render();

            $safeCode = preg_replace('/[^A-Za-z0-9_\-]+/', '_', (string) $campaign->code);
            $safeCode = trim((string) $safeCode, '_') ?: ('campaign_' . (int) $campaign->id);
            $filename = 'inventory_act_' . $safeCode . '_' . date('Ymd') . '.pdf';

            return Yii::$app->response->sendContentAsFile(
                (string) $dompdf->output(),
                $filename,
                [
                    'mimeType' => 'application/pdf',
                    'inline' => false,
                ]
            );
        }

        Yii::$app->response->format = Response::FORMAT_RAW;
        Yii::$app->response->headers->set('Content-Type', 'text/html; charset=UTF-8');

        return $html;
    }

    /**
     * Конструктор печати штрихкод-наклеек А4.
     */
    public function actionLabels($location_id = null, $category = null, $q = null)
    {
        $locationId = ($location_id !== null && $location_id !== '' && (int) $location_id > 0)
            ? (int) $location_id
            : null;

        $categoryFilter = in_array((string) $category, ['os', 'mc04'], true)
            ? (string) $category
            : '';

        $searchQuery = trim((string) ($q ?? ''));

        $query = $this->buildActiveEquipmentQuery(
            $locationId,
            $categoryFilter !== '' ? $categoryFilter : null,
            $searchQuery !== '' ? $searchQuery : null
        );

        $totalMatched = (int) (clone $query)->count();
        $equipments = $query->limit(self::MAX_LABELS_LIST_LIMIT)->all();

        $locations = $this->getActiveLocations();
        $layouts = InventoryLabelService::layouts();

        return $this->render('labels', [
            'equipments' => $equipments,
            'totalMatched' => $totalMatched,
            'maxLimit' => self::MAX_PRINT_LABELS,
            'locations' => $locations,
            'layouts' => $layouts,
            'locationId' => $locationId,
            'category' => $categoryFilter,
            'searchQuery' => $searchQuery,
        ]);
    }

    /**
     * GET/POST: генерация листов наклеек А4 в HTML (печать браузером) или PDF (Dompdf).
     */
    public function actionPrintLabels()
    {
        $request = Yii::$app->request;
        $params = $request->isPost ? $request->post() : $request->get();

        $layouts = InventoryLabelService::layouts();
        $layoutKey = (string) ($params['layout'] ?? '3x8');
        if (!array_key_exists($layoutKey, $layouts)) {
            $layoutKey = array_key_first($layouts) ?: '3x8';
        }

        $codeMode = (string) ($params['code_mode'] ?? 'asset_and_inv');
        if (!in_array($codeMode, ['asset_and_inv', 'inv_only'], true)) {
            $codeMode = 'asset_and_inv';
        }

        $format = strtolower(trim((string) ($params['format'] ?? 'html')));
        if (!in_array($format, ['html', 'pdf'], true)) {
            $format = 'html';
        }

        $printAll = !empty($params['print_all']) && (string) $params['print_all'] !== '0';

        $rawIds = $params['ids'] ?? [];
        if (is_string($rawIds)) {
            $rawIds = array_filter(array_map('trim', explode(',', $rawIds)));
        }

        $ids = [];
        if (is_array($rawIds)) {
            foreach ($rawIds as $rawId) {
                $intId = (int) $rawId;
                if ($intId > 0) {
                    $ids[$intId] = $intId;
                }
                if (count($ids) >= self::MAX_PRINT_LABELS) {
                    break;
                }
            }
        }
        $ids = array_values($ids);

        $equipments = [];
        if ($ids !== [] && !$printAll) {
            $equipments = Equipment::find()
                ->alias('e')
                ->with(['location', 'equipmentStatus'])
                ->leftJoin(['l' => Location::tableName()], 'l.id = e.location_id')
                ->andWhere(['e.id' => $ids])
                ->andWhere(['or', ['e.is_deleted' => false], ['e.is_deleted' => null]])
                ->andWhere(['or', ['e.is_archived' => false], ['e.is_archived' => null]])
                ->orderBy(['l.name' => SORT_ASC, 'e.id' => SORT_ASC])
                ->limit(self::MAX_PRINT_LABELS)
                ->all();
        } elseif ($printAll) {
            $locationRaw = $params['location_id'] ?? null;
            $locationId = ($locationRaw !== null && $locationRaw !== '' && (int) $locationRaw > 0)
                ? (int) $locationRaw
                : null;
            $category = in_array((string) ($params['category'] ?? ''), ['os', 'mc04'], true)
                ? (string) $params['category']
                : null;
            $q = trim((string) ($params['q'] ?? ''));

            $equipments = $this->buildActiveEquipmentQuery($locationId, $category, $q !== '' ? $q : null)
                ->limit(self::MAX_PRINT_LABELS)
                ->all();
        } else {
            Yii::$app->session->setFlash('warning', 'Выберите хотя бы одно техническое средство для печати наклеек.');

            return $this->redirect(['labels']);
        }

        if ($equipments === []) {
            Yii::$app->session->setFlash('warning', 'Не найдено активных технических средств для формирования наклеек.');

            return $this->redirect(['labels']);
        }

        if ($format === 'pdf') {
            $pdfBinary = InventoryLabelService::renderA4SheetPdf($equipments, $layoutKey, $codeMode);
            $filename = 'ias_labels_' . $layoutKey . '_' . date('Ymd_His') . '.pdf';

            return Yii::$app->response->sendContentAsFile(
                $pdfBinary,
                $filename,
                [
                    'mimeType' => 'application/pdf',
                    'inline' => false,
                ]
            );
        }

        $sheetHtml = InventoryLabelService::renderA4SheetHtml($equipments, $layoutKey, $codeMode, false);
        if (stripos($sheetHtml, 'window.print()') !== false) {
            $html = $sheetHtml;
        } else {
            $layoutMeta = $layouts[$layoutKey] ?? ['label' => $layoutKey, 'cols' => 3, 'rows' => 8];
            $perSheet = max(1, (int) ($layoutMeta['cols'] ?? 3) * (int) ($layoutMeta['rows'] ?? 8));
            $sheetCount = (int) ceil(count($equipments) / $perSheet);

            $html = $this->injectBrowserPrintToolbar(
                $sheetHtml,
                count($equipments),
                $sheetCount,
                (string) ($layoutMeta['label'] ?? $layoutKey)
            );
        }

        Yii::$app->response->format = Response::FORMAT_RAW;
        Yii::$app->response->headers->set('Content-Type', 'text/html; charset=UTF-8');

        return $html;
    }

    /**
     * Добавляет непечатаемую панель управления печатью А4 в HTML-вывод для браузера.
     */
    private function injectBrowserPrintToolbar(
        string $sheetHtml,
        int $labelCount,
        int $sheetCount,
        string $layoutLabel
    ): string {
        $backUrl = Url::to(['labels']);
        $toolbarStyle = '<style>'
            . '.ias-print-toolbar{position:sticky;top:0;z-index:9999;display:flex;flex-wrap:wrap;align-items:center;'
            . 'justify-content:space-between;gap:12px;padding:10px 16px;background:#101828;color:#F8F9FB;'
            . 'font-family:"Segoe UI",system-ui,-apple-system,sans-serif;font-size:13px;box-shadow:0 2px 8px rgba(0,0,0,.2);}'
            . '.ias-print-toolbar__meta{display:flex;flex-wrap:wrap;align-items:center;gap:12px;}'
            . '.ias-print-toolbar__pill{background:rgba(255,255,255,.12);padding:3px 10px;border-radius:999px;font-weight:600;}'
            . '.ias-print-toolbar__actions{display:flex;align-items:center;gap:8px;}'
            . '.ias-print-toolbar__btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:6px;'
            . 'border:1px solid transparent;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;}'
            . '.ias-print-toolbar__btn--primary{background:#1D4ED8;color:#FFFFFF;}'
            . '.ias-print-toolbar__btn--primary:hover{background:#1E40AF;}'
            . '.ias-print-toolbar__btn--ghost{background:transparent;color:#E2E8F0;border-color:rgba(255,255,255,.28);}'
            . '.ias-print-toolbar__btn--ghost:hover{background:rgba(255,255,255,.1);color:#FFFFFF;}'
            . '@media print{.ias-print-toolbar{display:none !important;}}'
            . '</style>';

        $toolbarHtml = '<div class="ias-print-toolbar" role="region" aria-label="Панель печати наклеек А4">'
            . '<div class="ias-print-toolbar__meta">'
            . '<strong>Печать наклеек А4</strong>'
            . '<span class="ias-print-toolbar__pill">Наклеек: ' . $labelCount . '</span>'
            . '<span class="ias-print-toolbar__pill">Листов А4: ' . $sheetCount . '</span>'
            . '<span>Сетка: ' . Html::encode($layoutLabel) . '</span>'
            . '<span>Масштаб при печати: 100%, поля: 0 мм</span>'
            . '</div>'
            . '<div class="ias-print-toolbar__actions">'
            . '<button type="button" class="ias-print-toolbar__btn ias-print-toolbar__btn--primary" onclick="window.print()">Печать (А4)</button>'
            . '<a href="' . Html::encode($backUrl) . '" class="ias-print-toolbar__btn ias-print-toolbar__btn--ghost">К конструктору</a>'
            . '</div>'
            . '</div>';

        if (stripos($sheetHtml, '<body') !== false) {
            if (stripos($sheetHtml, '</head>') !== false) {
                $sheetHtml = preg_replace('/<\/head>/i', $toolbarStyle . '</head>', $sheetHtml, 1) ?? $sheetHtml;
            } else {
                $sheetHtml = $toolbarStyle . $sheetHtml;
            }

            return preg_replace('/(<body\b[^>]*>)/i', '$1' . $toolbarHtml, $sheetHtml, 1) ?? ($toolbarHtml . $sheetHtml);
        }

        return '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8">'
            . '<title>Печать наклеек А4 — ИАС УТС</title>'
            . $toolbarStyle
            . '</head><body style="margin:0;background:#E4E7EC;">'
            . $toolbarHtml
            . $sheetHtml
            . '</body></html>';
    }

    /**
     * Нормализует JSON-ответ от InventoryService::scanCode / updateItemStatus.
     */
    private function normalizeActionResult(array $result, int $campaignId): array
    {
        $statusLabels = InventoryItem::statusLabels();

        if (isset($result['item']) && $result['item'] instanceof InventoryItem) {
            $result['item'] = $this->serializeItem($result['item'], $statusLabels);
        } elseif (isset($result['item']) && is_array($result['item'])) {
            $itemStatus = (string) ($result['item']['reconciliation_status'] ?? $result['status'] ?? '');
            if ($itemStatus !== '' && empty($result['item']['status_label']) && isset($statusLabels[$itemStatus])) {
                $result['item']['status_label'] = $statusLabels[$itemStatus];
            }
        }

        if (!isset($result['stats']) || !is_array($result['stats'])) {
            $result['stats'] = InventoryService::getCampaignStats($campaignId);
        }

        return $result;
    }

    /**
     * Преобразует модель InventoryItem в плоский массив для UI.
     */
    private function serializeItem(InventoryItem $item, array $statusLabels): array
    {
        $eq = $item->equipment;
        $status = (string) $item->reconciliation_status;

        return [
            'id' => (int) $item->id,
            'equipment_id' => $item->equipment_id !== null ? (int) $item->equipment_id : null,
            'asset_code' => $eq && isset($eq->asset_code) ? (string) $eq->asset_code : '',
            'inventory_number' => $eq ? (string) ($eq->inventory_number ?? '') : '',
            'serial_number' => $eq ? (string) ($eq->serial_number ?? '') : '',
            'equipment_name' => $eq ? (string) ($eq->name ?? '') : '',
            'scanned_code' => (string) ($item->scanned_code ?? ''),
            'expected_location_id' => $item->expected_location_id !== null ? (int) $item->expected_location_id : null,
            'expected_location_name' => $item->expectedLocation ? (string) $item->expectedLocation->name : '',
            'actual_location_id' => $item->actual_location_id !== null ? (int) $item->actual_location_id : null,
            'actual_location_name' => $item->actualLocation ? (string) $item->actualLocation->name : '',
            'expected_user_name' => $item->expectedUser ? (string) $item->expectedUser->full_name : '',
            'reconciliation_status' => $status,
            'status_label' => $statusLabels[$status] ?? $status,
            'scan_method' => (string) ($item->scan_method ?? ''),
            'scanned_by_name' => $item->scannedByUser ? (string) $item->scannedByUser->full_name : '',
            'scanned_at' => $item->scanned_at ? (string) $item->scanned_at : '',
            'note' => (string) ($item->note ?? ''),
        ];
    }

    private function findCampaign(int $id): InventoryCampaign
    {
        $campaign = InventoryCampaign::find()
            ->with(['scopeLocation', 'createdByUser'])
            ->where(['id' => $id])
            ->one();

        if ($campaign === null) {
            throw new NotFoundHttpException('Кампания инвентаризации не найдена.');
        }

        return $campaign;
    }

    /**
     * @return Location[]
     */
    private function getActiveLocations(): array
    {
        return Location::find()
            ->where(['or', ['is_archived' => false], ['is_archived' => null]])
            ->orderBy(['name' => SORT_ASC])
            ->all();
    }

    private function buildActiveEquipmentQuery(?int $locationId = null, ?string $category = null, ?string $q = null)
    {
        $query = Equipment::find()
            ->alias('e')
            ->with(['location', 'equipmentStatus', 'responsibleUser'])
            ->leftJoin(['l' => Location::tableName()], 'l.id = e.location_id')
            ->andWhere(['or', ['e.is_deleted' => false], ['e.is_deleted' => null]])
            ->andWhere(['or', ['e.is_archived' => false], ['e.is_archived' => null]]);

        if ($locationId !== null && $locationId > 0) {
            $query->andWhere(['e.location_id' => $locationId]);
        }

        $schema = Equipment::getTableSchema();
        $hasAccountingCategory = $schema !== null && isset($schema->columns['accounting_category']);
        $hasAssetCode = $schema !== null && isset($schema->columns['asset_code']);

        if ($category === 'mc04') {
            if ($hasAccountingCategory) {
                $query->andWhere(['e.accounting_category' => 'mc04']);
            } else {
                $query->andWhere([
                    'or',
                    ['ilike', 'e.inventory_number', 'МЦ%', false],
                    ['ilike', 'e.inventory_number', 'MC%', false],
                ]);
            }
        } elseif ($category === 'os') {
            if ($hasAccountingCategory) {
                $query->andWhere(['or', ['e.accounting_category' => 'os'], ['e.accounting_category' => null]]);
            } else {
                $query->andWhere([
                    'and',
                    ['not', ['ilike', 'e.inventory_number', 'МЦ%', false]],
                    ['not', ['ilike', 'e.inventory_number', 'MC%', false]],
                ]);
            }
        }

        if ($q !== null && $q !== '') {
            $or = [
                'or',
                ['ilike', 'e.inventory_number', $q],
                ['ilike', 'e.serial_number', $q],
                ['ilike', 'e.name', $q],
                ['ilike', 'l.name', $q],
            ];
            if ($hasAssetCode) {
                $or[] = ['ilike', 'e.asset_code', $q];
            }
            $query->andWhere($or);
        }

        $query->orderBy([
            'l.name' => SORT_ASC,
            'e.id' => SORT_ASC,
        ]);

        return $query;
    }

    private function getRequestPayload(): array
    {
        $request = Yii::$app->request;
        $contentType = strtolower((string) $request->getContentType());
        if (strpos($contentType, 'application/json') !== false) {
            $raw = $request->getRawBody();
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return $request->post();
    }
}
