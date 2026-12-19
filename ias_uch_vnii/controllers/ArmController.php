<?php

namespace app\controllers;

use app\models\entities\Equipment;
use app\models\entities\EquipmentTypes;
use app\models\entities\EquipmentLink;
use app\models\entities\EquipmentImportLog;
use app\models\entities\EquipHistory;
use app\models\entities\DeskAttachments;
use app\models\entities\PartCharValues;
use app\models\entities\SprParts;
use app\models\entities\SprChars;
use app\models\entities\Users;
use app\models\entities\Location;
use app\models\dictionaries\DicEquipmentStatus;
use app\models\search\ArmSearch;
use app\components\AuditLog;
use app\components\EquipmentAttachmentService;
use app\components\EquipmentCharCatalog;
use app\components\EquipmentKitHelper;
use app\components\EquipmentPartCharService;
use app\components\EquipmentReplacementService;
use app\components\EquipmentSecretService;
use app\components\InventoryLabelService;
use app\components\KitIssuanceService;
use app\components\UserEquipmentCardService;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;
use yii\helpers\FileHelper;
use yii\web\Controller;
use yii\web\Response;
use yii\web\NotFoundHttpException;
use yii\web\UploadedFile;

/**
 * ArmController — учёт техники (оборудование, таблица equipment).
 * Доступен только администраторам.
 * Колонки грида соответствуют Основному учёту: Пользователь, Помещение, ЦП, ОЗУ, Диск,
 * Системный блок, Инв. №, Монитор, Имя ПК, IP адрес, ОС, Комментарий (см. docs/МАППИНГ_КОЛОНОК_УЧЕТ_ТС.md).
 */
class ArmController extends Controller
{
    private const IMPORT_MAX_SIZE_BYTES = 15728640; // 15 MB

    private EquipmentAttachmentService $equipmentAttachmentService;
    private EquipmentSecretService $equipmentSecretService;

    public function init()
    {
        parent::init();
        $this->equipmentAttachmentService = new EquipmentAttachmentService();
        $this->equipmentSecretService = new EquipmentSecretService();
    }

    public function behaviors()
    {
        $adminOnly = [
            'create',
            'create-modal',
            'delete',
            'reassign',
            'get-selected-info',
            'system-blocks',
            'user-primary-location',
            'link-components',
            'issue-kit',
            'issue-kit-options',
            'replace-options',
            'export-xlsx',
            'export-fleet-summary',
            'import-template-xlsx',
            'import-preview',
            'import-apply',
            'reveal-secret',
        ];

        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'actions' => $adminOnly,
                        'allow' => true,
                        'roles' => ['@'],
                        'matchCallback' => function () {
                            return Yii::$app->user->identity && Yii::$app->user->identity->isAdministrator();
                        },
                    ],
                    [
                        'actions' => $adminOnly,
                        'allow' => false,
                    ],
                    [
                        'actions' => ['passport'],
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                    [
                        'allow' => true,
                        'roles' => ['@'],
                        'matchCallback' => function () {
                            return Yii::$app->user->identity && Yii::$app->user->identity->canAccessArm();
                        },
                    ],
                ],
                'denyCallback' => function () {
                    throw new \yii\web\ForbiddenHttpException('Доступ запрещён.');
                },
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'delete' => ['POST'],
                    'update' => ['GET', 'POST'],
                    'update-modal' => ['GET', 'POST'],
                    'passport' => ['GET'],
                    'export-fleet-summary' => ['GET'],
                    'reassign' => ['POST'],
                    'get-selected-info' => ['POST'],
                    'link-components' => ['POST'],
                    'issue-kit' => ['POST'],
                    'issue-kit-options' => ['GET'],
                    'replace-options' => ['GET'],
                    'import-preview' => ['POST'],
                    'import-apply' => ['POST'],
                    'upload-photo' => ['POST'],
                    'delete-photo' => ['POST'],
                    'reveal-secret' => ['POST'],
                ],
            ],
        ];
    }

    /**
     * Список ТС: страница с AG Grid (данные подгружаются через actionGetGridData).
     */
    public function actionIndex()
    {
        return $this->renderEquipmentListPage('exclude_warehouse', 'Учет ТС', ['arm/get-grid-data'], ['arm/export-xlsx']);
    }

    /**
     * @param string[] $gridDataRoute
     * @param string[] $exportRoute
     */
    protected function renderEquipmentListPage(
        string $locationScope,
        string $pageTitle,
        array $gridDataRoute,
        array $exportRoute
    ): string {
        $equipmentTypes = EquipmentTypes::getListForTabs($locationScope);
        $users = ArrayHelper::map(
            Users::find()->orderBy(['full_name' => SORT_ASC])->all(),
            'id',
            function (Users $u) { return $u->getDisplayName(); }
        );
        $locations = ArrayHelper::map(Location::find()->orderBy(['name' => SORT_ASC])->all(), 'id', 'name');
        $warehouseLocations = ArrayHelper::map(
            Location::find()->where(['location_type' => 'склад'])->orderBy(['name' => SORT_ASC])->all(),
            'id',
            'name'
        );
        $statuses = DicEquipmentStatus::getList();
        $users = $this->sortLabeledMapAlphabetically($users);
        $locations = $this->sortLabeledMapAlphabetically($locations);
        $warehouseLocations = $this->sortLabeledMapAlphabetically($warehouseLocations);
        $statuses = $this->sortLabeledMapAlphabetically($statuses);
        $isAdmin = !Yii::$app->user->isGuest
            && Yii::$app->user->identity
            && Yii::$app->user->identity->isAdministrator();

        $hideAllEquipmentTab = $locationScope === 'warehouse_only';
        $defaultEquipmentTypeId = '';
        if ($hideAllEquipmentTab && $equipmentTypes !== []) {
            $defaultEquipmentTypeId = (string) ($equipmentTypes[0]['id'] ?? '');
        }

        return $this->render('@app/views/arm/index', [
            'pageTitle' => $pageTitle,
            'locationScope' => $locationScope,
            'gridDataRoute' => $gridDataRoute,
            'exportRoute' => $exportRoute,
            'hideAllEquipmentTab' => $hideAllEquipmentTab,
            'defaultEquipmentTypeId' => $defaultEquipmentTypeId,
            'equipmentTypes' => $equipmentTypes,
            'users' => $users,
            'locations' => $locations,
            'warehouseLocations' => $warehouseLocations,
            'statuses' => $statuses,
            'isAdmin' => $isAdmin,
        ]);
    }

    /**
     * Список типов техники для вкладок (из уникальных equipment.equipment_type, как в дампе).
     * Возвращает [['id' => тип, 'name' => тип], ...]
     *
     * @deprecated use EquipmentTypes::getListForTabs($locationScope)
     */
    private function getEquipmentTypesForTabs(?string $locationScope = null): array
    {
        return EquipmentTypes::getListForTabs($locationScope);
    }

    /**
     * JSON для AG Grid учёта ТС.
     * Поля соответствуют колонкам Основного учёта (маппинг — в docs/МАППИНГ_КОЛОНОК_УЧЕТ_ТС.md).
     * ЦП, ОЗУ, Диск, Монитор, Имя ПК, IP, ОС подтягиваются из part_char_values при наличии таблиц.
     */
    public function actionGetGridData()
    {
        return $this->buildGridDataJsonResponse('exclude_warehouse');
    }

    /**
     * @param string $defaultLocationScope exclude_warehouse|warehouse_only
     */
    protected function buildGridDataJsonResponse(string $defaultLocationScope): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        try {
            $params = Yii::$app->request->queryParams;
            $params['ArmSearch'] = $params['ArmSearch'] ?? [];
            $scopeFromRequest = trim((string) ($params['location_scope'] ?? $params['ArmSearch']['location_scope'] ?? ''));
            $params['ArmSearch']['location_scope'] = $scopeFromRequest !== ''
                ? $scopeFromRequest
                : $defaultLocationScope;
            // Вкладки передают equipment_type в корне; ArmSearch ожидает ArmSearch[equipment_type]. Для «Вся техника» не передаём пустое значение.
            $eqType = isset($params['equipment_type']) ? trim((string) $params['equipment_type']) : '';
            if ($eqType !== '') {
                $params['ArmSearch'] = $params['ArmSearch'] ?? [];
                $params['ArmSearch']['equipment_type'] = $eqType;
            }
            $filterModelRaw = isset($params['filterModel']) ? trim((string) $params['filterModel']) : '';
            $sortModelRaw = isset($params['sortModel']) ? trim((string) $params['sortModel']) : '';
            if ($filterModelRaw !== '') {
                $params['ArmSearch'] = $params['ArmSearch'] ?? [];
                $params['ArmSearch']['ag_filter_model'] = $filterModelRaw;
            }
            if ($sortModelRaw !== '') {
                $params['ArmSearch'] = $params['ArmSearch'] ?? [];
                $params['ArmSearch']['ag_sort_model'] = $sortModelRaw;
            }
            $quickSearch = isset($params['quickSearch']) ? trim((string) $params['quickSearch']) : '';
            if ($quickSearch !== '') {
                $params['ArmSearch'] = $params['ArmSearch'] ?? [];
                $params['ArmSearch']['quick_search'] = $quickSearch;
            }

            $searchModel = new ArmSearch();
            $dataProvider = $searchModel->search($params);
            $dataProvider->pagination = false;

            $showTypeWithNameInGrid = trim((string) $searchModel->equipment_type) === '';

            $total = (int) $dataProvider->getTotalCount();
            $models = $dataProvider->getModels();
            $modelIds = array_map(static fn($m) => (int) $m->id, $models);
            $charsByEquipment = $this->loadPartCharValuesByEquipment($modelIds);
            $linksByParent = $this->loadLinkedComponents($modelIds);
            $hasPrinterPasswordByEquipment = $this->equipmentSecretService->hasSecretsBatch(
                $modelIds,
                EquipmentSecretService::KEY_PRINTER_PASSWORD
            );
            $previousUsersByEquipment = $params['ArmSearch']['location_scope'] === 'warehouse_only'
                ? EquipHistory::loadPreviousResponsibleNames($modelIds)
                : [];
            $data = [];
            foreach ($models as $model) {
                $chars = $charsByEquipment[$model->id] ?? [];
                $linked = $linksByParent[(int) $model->id] ?? ['monitor' => [], 'disk' => [], 'ups' => []];
                $hasLinkedMonitors = !empty($linked['monitor']);
                $monitorCharForGrid = $hasLinkedMonitors ? (string) ($chars['monitor'] ?? '') : '';
                // Встроенные накопители ПК — в part_char_values; связи equipment_links — отдельные единицы учёта.
                $diskLines = EquipmentCharCatalog::formatDiskGridLines(
                    (string) ($chars['disk'] ?? ''),
                    $linked['disk']
                );
                $statusName = $model->equipmentStatus ? (string) $model->equipmentStatus->status_name : '';
                $statusCode = $model->equipmentStatus ? (string) $model->equipmentStatus->status_code : '';
                $row = [
                    'id' => $model->id,
                    'is_host' => EquipmentKitHelper::isHostEquipment($model),
                    'user_name' => $model->responsibleUser ? $model->responsibleUser->getDisplayName() : '',
                    'previous_user_name' => (string) ($previousUsersByEquipment[(int) $model->id] ?? ''),
                    'location_name' => $model->location ? $model->location->name : '',
                    'status_id' => (int) $model->status_id,
                    'status_name' => $statusName,
                    'status_code' => $statusCode,
                    'status_color' => $this->resolveStatusColor($statusCode, $statusName),
                    'cpu' => $chars['cpu'] ?? '',
                    'ram' => $chars['ram'] ?? '',
                    'disk' => $diskLines !== [] ? implode("\n", $diskLines) : '',
                    'disk_lines' => $diskLines,
                    'system_block' => $showTypeWithNameInGrid
                        ? $this->formatEquipmentTypeAndNameForGrid($model)
                        : (string) ($model->name ?? ''),
                    'inventory_number' => $model->inventory_number ?? '',
                    'purchase_date' => $this->formatPurchaseDateForGrid($model),
                    'monitor' => EquipmentCharCatalog::formatMonitorColumnValue(
                        $monitorCharForGrid,
                        $linked['monitor']
                    ),
                    'monitor_char' => $monitorCharForGrid,
                    'monitor_list' => $linked['monitor'],
                    'disk_list' => $linked['disk'],
                    'ups' => EquipmentCharCatalog::formatMonitorColumnValue('', $linked['ups']),
                    'ups_list' => $linked['ups'],
                    'hostname' => $chars['hostname'] ?? '',
                    'ip' => $this->formatIpForGrid($model, $chars),
                    'os' => $chars['os'] ?? '',
                    'screen_diagonal' => $chars['screen_diagonal'] ?? '',
                    'cartridge_procurement' => $this->formatCartridgeProcurementForGrid($model),
                    'other_tech' => $this->formatOtherTechForGrid($model, $chars),
                    'has_printer_password' => !empty($hasPrinterPasswordByEquipment[(int) $model->id]),
                ];
                foreach (EquipmentCharCatalog::getArmGridExtraPartCharFields() as $extraField) {
                    if ($extraField === 'printer_password') {
                        $row[$extraField] = !empty($hasPrinterPasswordByEquipment[(int) $model->id])
                            ? EquipmentSecretService::MASK_PLACEHOLDER
                            : '';
                        continue;
                    }
                    $row[$extraField] = $chars[$extraField] ?? '';
                }
                $data[] = $row;
            }
            return ['success' => true, 'data' => $data, 'total' => $total];
        } catch (\Throwable $e) {
            Yii::error('ArmController::buildGridDataJsonResponse failed: ' . $e->getMessage(), __METHOD__);
            return ['success' => false, 'message' => 'Ошибка загрузки данных таблицы.', 'data' => [], 'total' => 0];
        }
    }

    /**
     * Загружает значения из part_char_values по списку id оборудования.
     * Поддерживаются схемы: part_char_values.id_arm = equipment.id или part_char_values.equipment_id = equipment.id.
     * Возвращает [ equipment_id => [ 'cpu' => ..., 'ram' => ..., ... ], ... ].
     */
    private function loadPartCharValuesByEquipment(array $equipmentIds): array
    {
        if (empty($equipmentIds)) {
            return [];
        }
        $db = Yii::$app->db;
        $idCol = 'id_arm';
        try {
            $schema = $db->getTableSchema('part_char_values', false);
            if (!$schema) {
                return array_fill_keys($equipmentIds, []);
            }
            if (isset($schema->columns['equipment_id'])) {
                $idCol = 'equipment_id';
            }
        } catch (\Throwable $e) {
            return array_fill_keys($equipmentIds, []);
        }
        try {
            $rows = (new \yii\db\Query())
                ->select([
                    'eq_id' => 'pcv.' . $idCol,
                    'part_name' => 'sp.name',
                    'char_name' => 'sc.name',
                    'value_text' => new \yii\db\Expression('COALESCE(pcv.value_text, pcv.value_num::text)'),
                ])
                ->from(['pcv' => 'part_char_values'])
                ->innerJoin(['sp' => 'spr_parts'], 'sp.id = pcv.part_id')
                ->innerJoin(['sc' => 'spr_chars'], 'sc.id = pcv.char_id')
                ->where(['pcv.' . $idCol => $equipmentIds])
                // Ограничиваем выборку только релевантными частями (CPU/RAM/Disk/Monitor/ПК).
                // Это снижает количество строк, которые потом фильтруются в PHP.
                ->andWhere(new \yii\db\Expression(
                    "(" .
                    "sp.name IN ('ЦП', 'ОЗУ', 'Накопитель', 'Монитор', 'ПК') " .
                    "OR LOWER(sp.name) LIKE '%cpu%' " .
                    "OR LOWER(sp.name) LIKE '%процессор%' " .
                    "OR LOWER(sp.name) LIKE '%цпу%' " .
                    "OR LOWER(sp.name) LIKE '%цп%' " .
                    "OR LOWER(sp.name) LIKE '%оператив%' " .
                    "OR LOWER(sp.name) LIKE '%память%' " .
                    "OR LOWER(sp.name) LIKE '%озу%' " .
                    "OR LOWER(sp.name) LIKE '%ram%' " .
                    "OR LOWER(sp.name) LIKE '%диск%' " .
                    "OR LOWER(sp.name) LIKE '%накопитель%' " .
                    "OR LOWER(sp.name) LIKE '%жестк%' " .
                    "OR LOWER(sp.name) LIKE '%hdd%' " .
                    "OR LOWER(sp.name) LIKE '%ssd%' " .
                    "OR LOWER(sp.name) LIKE '%монитор%' " .
                    "OR LOWER(sp.name) LIKE '%пк%' " .
                    "OR LOWER(sp.name) LIKE '%компьют%' " .
                    "OR sp.name = 'Принтер' " .
                    "OR sp.name = 'Сканер' " .
                    "OR sp.name = 'Прочее' " .
                    "OR sp.name = 'ИБП' " .
                    "OR LOWER(sp.name) LIKE '%ибп%' " .
                    "OR LOWER(sp.name) LIKE '%ups%'" .
                    ")"
                ))
                ->all($db);
        } catch (\Throwable $e) {
            return array_fill_keys($equipmentIds, []);
        }
        $out = array_fill_keys($equipmentIds, []);
        foreach ($rows as $row) {
            $id = (int) $row['eq_id'];
            if (!isset($out[$id])) {
                continue;
            }
            $part = trim((string) $row['part_name']);
            $char = trim((string) $row['char_name']);
            $val = trim((string) ($row['value_text'] ?? ''));
            if ($val === '') {
                continue;
            }
            $p = mb_strtolower($part, 'UTF-8');
            $c = mb_strtolower($char, 'UTF-8');
            // Быстрый путь под текущие справочники БД (tech_accounting)
            if ($part === 'ЦП' && $char === 'Модель') {
                $out[$id]['cpu'] = $val;
                continue;
            }
            if ($part === 'ЦП' && $char === 'Количество процессоров') {
                $out[$id]['cpu_count'] = $val;
                continue;
            }
            if ($part === 'ОЗУ' && $char === 'Объём') {
                $out[$id]['ram'] = $val;
                continue;
            }
            if ($part === 'Накопитель') {
                $out[$id]['disk'] = isset($out[$id]['disk']) ? $out[$id]['disk'] . ', ' . $val : $val;
                continue;
            }
            if ($part === 'Монитор' && (strpos($c, 'диагональ') !== false)) {
                $out[$id]['screen_diagonal'] = $val;
                continue;
            }
            if ($part === 'Монитор' && ($char === 'Модель' || strpos($c, 'модель') !== false)) {
                $out[$id]['monitor'] = isset($out[$id]['monitor']) ? $out[$id]['monitor'] . ', ' . $val : $val;
                continue;
            }
            if ($part === 'Монитор' && (strpos($c, '№ монитора') !== false || (strpos($c, 'номер') !== false && strpos($c, 'диагональ') === false))) {
                $out[$id]['monitor_inv'] = isset($out[$id]['monitor_inv']) ? $out[$id]['monitor_inv'] . ', ' . $val : $val;
                continue;
            }
            if ($part === 'ПК' && $char === 'Имя ПК') {
                $out[$id]['hostname'] = $val;
                continue;
            }
            if ($part === 'ПК' && $char === 'IP адрес') {
                $out[$id]['ip'] = $val;
                continue;
            }
            if ($part === 'Принтер') {
                $printerKeys = EquipmentCharCatalog::getPrinterMfuPartCharKeyByCharName();
                if (isset($printerKeys[$char])) {
                    if ($printerKeys[$char] === EquipmentSecretService::KEY_PRINTER_PASSWORD) {
                        continue;
                    }
                    $out[$id][$printerKeys[$char]] = $val;
                    continue;
                }
                if ($char === 'IP адрес') {
                    $out[$id]['ip'] = $val;
                    continue;
                }
            }
            if ($part === 'Сканер') {
                $scannerKeys = EquipmentCharCatalog::getScannerPartCharKeyByCharName();
                if (isset($scannerKeys[$char])) {
                    $out[$id][$scannerKeys[$char]] = $val;
                }
                continue;
            }
            if ($part === 'Прочее') {
                $miscKeys = EquipmentCharCatalog::getMiscPartCharKeyByCharName();
                if (isset($miscKeys[$char])) {
                    $out[$id][$miscKeys[$char]] = $val;
                }
                continue;
            }
            if ($part === 'ПК' && $char === 'ОС') {
                $out[$id]['os'] = $val;
                continue;
            }
            if ($part === 'ИБП' && $char === 'Модель аккумулятора') {
                $out[$id]['ups_battery'] = $val;
                continue;
            }
            if ($part === 'ИБП' && $char === 'Дата замены аккумулятора') {
                $out[$id]['ups_battery_replaced_at'] = $val;
                continue;
            }
            if ($part === 'ИБП' && $char === 'Срок службы аккумулятора') {
                $out[$id]['ups_battery_service_life'] = $val;
                continue;
            }
            // ЦП (как в гриде) — в БД может быть: ЦП, Процессор, CPU и т.д.
            if (($p === 'цп' || $p === 'цпу' || strpos($p, 'процессор') !== false || $p === 'cpu') && (strpos($c, 'модель') !== false || strpos($c, 'частота') !== false)) {
                $out[$id]['cpu'] = isset($out[$id]['cpu']) ? $out[$id]['cpu'] . ' ' . $val : $val;
            } elseif (($p === 'озу' || strpos($p, 'оператив') !== false || strpos($p, 'память') !== false || $p === 'ram') && (strpos($c, 'объем') !== false || strpos($c, 'объём') !== false)) {
                $out[$id]['ram'] = $val;
            } elseif (strpos($p, 'диск') !== false || strpos($p, 'накопитель') !== false || strpos($p, 'жесткий') !== false || $p === 'hdd' || $p === 'ssd') {
                $out[$id]['disk'] = isset($out[$id]['disk']) ? $out[$id]['disk'] . ', ' . $val : $val;
            } elseif (strpos($p, 'монитор') !== false && strpos($c, 'диагональ') !== false) {
                $out[$id]['screen_diagonal'] = $val;
            } elseif (strpos($p, 'монитор') !== false && (strpos($c, 'модель') !== false || $c === '')) {
                $out[$id]['monitor'] = isset($out[$id]['monitor']) ? $out[$id]['monitor'] . ', ' . $val : $val;
            } elseif (strpos($p, 'монитор') !== false && (strpos($c, '№') !== false || strpos($c, 'номер') !== false)) {
                $out[$id]['monitor_inv'] = isset($out[$id]['monitor_inv']) ? $out[$id]['monitor_inv'] . ', ' . $val : $val;
            } elseif (strpos($c, 'имя пк') !== false || $c === 'hostname' || ($p === 'пк' && (strpos($c, 'имя') !== false || $c === 'hostname'))) {
                $out[$id]['hostname'] = $val;
            } elseif (strpos($c, 'ip') !== false && strpos($c, 'адрес') !== false || $c === 'ip') {
                $out[$id]['ip'] = $val;
            } elseif ($c === 'ос' || strpos($c, 'операционн') !== false) {
                $out[$id]['os'] = $val;
            } elseif (($p === 'ибп' || $p === 'ups' || strpos($p, 'ибп') !== false) && strpos($c, 'модель') !== false && strpos($c, 'аккумулятор') !== false) {
                $out[$id]['ups_battery'] = $val;
            } elseif (($p === 'ибп' || $p === 'ups' || strpos($p, 'ибп') !== false) && strpos($c, 'дата') !== false && strpos($c, 'замен') !== false && strpos($c, 'аккумулятор') !== false) {
                $out[$id]['ups_battery_replaced_at'] = $val;
            } elseif (($p === 'ибп' || $p === 'ups' || strpos($p, 'ибп') !== false) && strpos($c, 'срок') !== false && strpos($c, 'служб') !== false && strpos($c, 'аккумулятор') !== false) {
                $out[$id]['ups_battery_service_life'] = $val;
            }
        }
        return $out;
    }

    /**
     * Тон подсветки статуса в гриде: green | yellow | red | gray.
     */
    private function resolveStatusColor(string $statusCode, string $statusName): string
    {
        $code = mb_strtolower(trim($statusCode), 'UTF-8');
        $byCode = [
            'in_use' => 'green',
            'in_repair' => 'yellow',
            'faulty' => 'red',
            'writeoff' => 'red',
            'in_stock' => 'gray',
        ];
        if ($code !== '' && isset($byCode[$code])) {
            return $byCode[$code];
        }

        $s = mb_strtolower(trim($statusName), 'UTF-8');
        if (strpos($s, 'эксплуатац') !== false) {
            return 'green';
        }
        if (strpos($s, 'ремонт') !== false) {
            return 'yellow';
        }
        if (strpos($s, 'неисправ') !== false || strpos($s, 'списан') !== false) {
            return 'red';
        }
        if (strpos($s, 'склад') !== false || strpos($s, 'резерв') !== false) {
            return 'gray';
        }

        return 'gray';
    }

    private function isWarehouseLocationId(int $locationId): bool
    {
        $location = Location::findOne($locationId);
        if ($location === null) {
            return false;
        }

        return (string) $location->location_type === 'склад';
    }

    private function isEquipmentOnWarehouse(Equipment $model): bool
    {
        $locationId = $model->location_id;
        if ($locationId === null || (int) $locationId <= 0) {
            return false;
        }

        return $this->isWarehouseLocationId((int) $locationId);
    }

    /**
     * @param int[] $ids
     * @param array<int, int> $warehouseLocationsById
     * @param array<int, int> $statusesById
     * @param array<int, string> $descriptionsById
     * @return array{success: bool, message: string, updated?: int, details?: array}
     */
    private function applyMoveToWarehouse(
        array $ids,
        array $warehouseLocationsById,
        array $statusesById = [],
        array $descriptionsById = []
    ): array {
        $updated = 0;
        $responsibleUserChanged = 0;
        $locationChanged = 0;
        $statusChanged = 0;
        $descriptionChanged = 0;
        $errors = [];

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $linksDetached = $this->detachEquipmentLinksForWarehouseMoveBatch($ids);
            $this->clearHostKitBindingsAfterWarehouseMove($ids);

            foreach ($ids as $id) {
                $equipmentId = (int) $id;
                $warehouseLocationId = (int) ($warehouseLocationsById[$equipmentId] ?? 0);
                if ($warehouseLocationId <= 0) {
                    $errors[] = ['equipment_id' => $equipmentId, 'message' => 'Не указан склад назначения'];
                    continue;
                }

                $model = Equipment::find()
                    ->where(['id' => $equipmentId])
                    ->with('equipmentStatus')
                    ->one();
                if (!$model || $model->is_deleted || $model->is_archived) {
                    $errors[] = ['equipment_id' => $equipmentId, 'message' => 'Оборудование не найдено'];
                    continue;
                }
                if ($this->isEquipmentFinalStatus($model)) {
                    $errors[] = ['equipment_id' => $equipmentId, 'message' => 'Операции со списанным оборудованием запрещены'];
                    continue;
                }

                $changed = false;
                $oldResponsible = $model->responsible_user_id;
                $oldLocation = $model->location_id;
                if (!EquipHistory::idsEqual($model->location_id, $warehouseLocationId)) {
                    $model->location_id = $warehouseLocationId;
                    EquipHistory::log(
                        $model->id,
                        'move',
                        ['location_id' => $oldLocation],
                        ['location_id' => $model->location_id],
                        'move_to_warehouse'
                    );
                    $locationChanged++;
                    $changed = true;
                }

                if ($model->responsible_user_id !== null) {
                    $model->responsible_user_id = null;
                    EquipHistory::log(
                        $model->id,
                        'unassign',
                        ['responsible_user_id' => $oldResponsible],
                        ['responsible_user_id' => null],
                        'move_to_warehouse'
                    );
                    $responsibleUserChanged++;
                    $changed = true;
                }

                if (array_key_exists($equipmentId, $statusesById)) {
                    $newStatusId = (int) $statusesById[$equipmentId];
                    if ($newStatusId > 0 && !EquipHistory::idsEqual($model->status_id, $newStatusId)) {
                        $oldStatus = $model->status_id;
                        $model->status_id = $newStatusId;
                        EquipHistory::log(
                            $model->id,
                            'status_change',
                            ['status_id' => $oldStatus],
                            ['status_id' => $model->status_id],
                            'move_to_warehouse'
                        );
                        $statusChanged++;
                        $changed = true;
                    }
                }

                if (array_key_exists($equipmentId, $descriptionsById)) {
                    $prevDescription = $model->description !== null ? (string) $model->description : '';
                    $nextDescription = trim((string) $descriptionsById[$equipmentId]);
                    if ($nextDescription !== $prevDescription) {
                        $model->description = $nextDescription !== '' ? $nextDescription : null;
                        EquipHistory::log(
                            $model->id,
                            'update',
                            ['description' => $prevDescription !== '' ? $prevDescription : null],
                            ['description' => $model->description],
                            'move_to_warehouse'
                        );
                        $descriptionChanged++;
                        $changed = true;
                    }
                }

                if ($changed && $model->save(false)) {
                    $updated++;
                    AuditLog::log('equipment.move_to_warehouse', 'equipment', $model->id, 'success');
                    UserEquipmentCardService::invalidateByUserId((int) $oldResponsible);
                    UserEquipmentCardService::ensureCardForUser((int) $oldResponsible);
                } elseif ($changed) {
                    $errors[] = ['equipment_id' => $equipmentId, 'message' => 'Ошибка при сохранении'];
                }
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('ArmController::applyMoveToWarehouse failed: ' . $e->getMessage(), __METHOD__);

            return ['success' => false, 'message' => 'Ошибка перемещения на склад.'];
        }

        if ($updated === 0 && $errors !== []) {
            return [
                'success' => false,
                'message' => (string) ($errors[0]['message'] ?? 'Не удалось переместить оборудование на склад.'),
                'updated' => 0,
                'details' => [
                    'responsible_user_changed' => $responsibleUserChanged,
                    'location_changed' => $locationChanged,
                    'status_changed' => $statusChanged,
                    'description_changed' => $descriptionChanged,
                    'links_detached' => $linksDetached,
                    'errors' => $errors,
                ],
            ];
        }

        return [
            'success' => true,
            'message' => "На склад перемещено единиц техники: {$updated} из " . count($ids),
            'updated' => $updated,
            'details' => [
                'responsible_user_changed' => $responsibleUserChanged,
                'location_changed' => $locationChanged,
                'status_changed' => $statusChanged,
                'description_changed' => $descriptionChanged,
                'links_detached' => $linksDetached,
                'errors' => $errors,
            ],
        ];
    }

    /**
     * Снимает связи комплекта (СБ ↔ монитор/ИБП/диск) для всех перемещаемых на склад единиц.
     *
     * @param int[] $ids
     */
    private function detachEquipmentLinksForWarehouseMoveBatch(array $ids): int
    {
        if (Yii::$app->db->getTableSchema('equipment_links', false) === null) {
            return 0;
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === []) {
            return 0;
        }

        $links = EquipmentLink::find()
            ->where([
                'or',
                ['parent_equipment_id' => $ids],
                ['child_equipment_id' => $ids],
            ])
            ->all();

        $detached = 0;
        foreach ($links as $link) {
            $childId = (int) $link->child_equipment_id;
            $parentId = (int) $link->parent_equipment_id;
            $linkType = (string) $link->link_type;
            if ($link->delete()) {
                $detached++;
                EquipHistory::log(
                    $childId,
                    'update',
                    ['parent_equipment_id' => $parentId, 'link_type' => $linkType],
                    ['parent_equipment_id' => null, 'link_type' => null],
                    'move_to_warehouse_detach_kit'
                );
                AuditLog::log('equipment.move_to_warehouse', 'equipment', $childId, 'success', [
                    'action' => 'detach_kit_link',
                    'parent_id' => $parentId,
                    'link_type' => $linkType,
                ]);
                $this->clearHostKitPartCharsOnLinkDetach($parentId, $linkType);
            }
        }

        return $detached;
    }

    /**
     * @param int[] $ids
     */
    private function clearHostKitBindingsAfterWarehouseMove(array $ids): void
    {
        foreach ($ids as $id) {
            $model = Equipment::findOne((int) $id);
            if ($model === null || !$this->isHostEquipment($model)) {
                continue;
            }
            $this->clearHostPartCharsByPartName((int) $model->id, 'Монитор');
            $this->clearHostPartCharsByPartName((int) $model->id, 'ИБП');
        }
    }

    /**
     * Убирает с ПК дублирующие характеристики монитора/ИБП после снятия связи (иначе в гриде остаётся
     * неактивный текст без ссылки на карточку). Накопители в part_char не трогаем — это конфигурация ПК.
     */
    private function clearHostKitPartCharsOnLinkDetach(int $parentId, string $linkType): void
    {
        if ($parentId <= 0) {
            return;
        }

        $partName = match ($linkType) {
            EquipmentLink::TYPE_MONITOR => 'Монитор',
            EquipmentLink::TYPE_UPS => 'ИБП',
            default => null,
        };
        if ($partName === null) {
            return;
        }

        $this->clearHostPartCharsByPartName($parentId, $partName);
    }

    private function clearHostPartCharsByPartName(int $parentId, string $partName): void
    {
        if ($parentId <= 0 || Yii::$app->db->getTableSchema('part_char_values', false) === null) {
            return;
        }

        $part = SprParts::find()->where(['name' => $partName])->one();
        if ($part === null) {
            return;
        }

        $eqCol = $this->resolvePartCharEquipmentIdColumn();
        PartCharValues::deleteAll([
            $eqCol => $parentId,
            'part_id' => (int) $part->id,
        ]);
    }

    /**
     * Обычное переназначение: вместе с ПК/хостом переносятся привязанные монитор, диск, ИБП.
     *
     * @param int[] $ids
     * @return int[]
     */
    private function expandReassignIdsWithLinkedComponents(array $ids, string $operationMode): array
    {
        if ($operationMode !== 'reassign' || $ids === []) {
            return $ids;
        }

        if (Yii::$app->db->getTableSchema('equipment_links', false) === null) {
            return $ids;
        }

        $hostIds = [];
        $models = Equipment::find()
            ->where(['id' => $ids, 'is_deleted' => false, 'is_archived' => false])
            ->all();
        foreach ($models as $model) {
            if ($this->isHostEquipment($model)) {
                $hostIds[] = (int) $model->id;
            }
        }
        if ($hostIds === []) {
            return $ids;
        }

        $childIds = EquipmentLink::find()
            ->select('child_equipment_id')
            ->where(['parent_equipment_id' => $hostIds])
            ->column();
        $childIds = array_map('intval', $childIds);
        if ($childIds === []) {
            return $ids;
        }

        $activeChildIds = Equipment::find()
            ->select('id')
            ->where(['id' => $childIds, 'is_deleted' => false, 'is_archived' => false])
            ->column();

        return array_values(array_unique(array_merge($ids, array_map('intval', $activeChildIds))));
    }

    private function loadLinkedComponents(array $parentIds): array
    {
        if (empty($parentIds)) {
            return [];
        }
        $result = [];
        foreach ($parentIds as $pid) {
            $result[(int) $pid] = ['monitor' => [], 'disk' => [], 'ups' => []];
        }

        $linksSchema = Yii::$app->db->getTableSchema('equipment_links', false);
        if ($linksSchema === null) {
            return $result;
        }

        try {
            $rows = EquipmentLink::find()
                ->alias('l')
                ->select([
                    'l.parent_equipment_id',
                    'l.link_type',
                    'e.id AS child_id',
                    'e.name AS child_name',
                    'e.inventory_number AS child_inventory_number',
                    'e.description AS child_description',
                ])
                ->leftJoin(['e' => Equipment::tableName()], 'e.id = l.child_equipment_id')
                ->where(['l.parent_equipment_id' => $parentIds])
                ->asArray()
                ->all();
        } catch (\Throwable $e) {
            Yii::warning('loadLinkedComponents skipped: ' . $e->getMessage(), __METHOD__);
            return $result;
        }

        foreach ($rows as $row) {
            $pid = (int) $row['parent_equipment_id'];
            $type = (string) $row['link_type'];
            if (!isset($result[$pid][$type])) {
                continue;
            }
            $result[$pid][$type][] = [
                'id' => (int) $row['child_id'],
                'name' => (string) ($row['child_name'] ?? ''),
                'inventory_number' => (string) ($row['child_inventory_number'] ?? ''),
                'description' => (string) ($row['child_description'] ?? ''),
            ];
        }
        return $result;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $linkedComponents
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function enrichLinkedComponentsWithEquipmentDetails(array $linkedComponents): array
    {
        $childIds = [];
        foreach (['monitor', 'ups', 'disk'] as $type) {
            foreach ($linkedComponents[$type] ?? [] as $component) {
                $childId = (int) ($component['id'] ?? 0);
                if ($childId > 0) {
                    $childIds[$childId] = $childId;
                }
            }
        }
        if ($childIds === []) {
            return $linkedComponents;
        }

        $children = Equipment::find()
            ->where(['id' => array_values($childIds), 'is_deleted' => false])
            ->with(['location', 'equipmentStatus', 'responsibleUser'])
            ->indexBy('id')
            ->all();

        foreach (['monitor', 'ups', 'disk'] as $type) {
            $linkedComponents[$type] = array_map(
                static function (array $component) use ($children): array {
                    $child = $children[(int) ($component['id'] ?? 0)] ?? null;
                    if ($child === null) {
                        return $component;
                    }

                    return array_merge($component, [
                        'equipment_type' => $child->equipment_type,
                        'responsible_user_id' => $child->responsible_user_id,
                        'responsible_user_name' => $child->responsibleUser
                            ? $child->responsibleUser->getDisplayName()
                            : null,
                        'location_id' => $child->location_id,
                        'location_name' => $child->location ? $child->location->name : null,
                        'status_id' => $child->status_id,
                        'status_name' => $child->equipmentStatus
                            ? $child->equipmentStatus->status_name
                            : null,
                    ]);
                },
                $linkedComponents[$type] ?? []
            );
        }

        return $linkedComponents;
    }

    /**
     * @deprecated Используйте модальное окно на странице списка (actionCreateModal).
     */
    public function actionCreate()
    {
        if (Yii::$app->request->isPost) {
            $model = new Equipment();
            $model->loadDefaultValues();
            $result = $this->persistNewEquipment($model, Yii::$app->request->post());
            if ($result['success']) {
                Yii::$app->session->setFlash('success', $result['message']);
                return $this->redirect(['index']);
            }
            Yii::$app->session->setFlash('error', $result['message']);
        }

        return $this->redirect(['index']);
    }

    /**
     * Создание техники в модальном окне (GET — форма, POST — JSON).
     */
    public function actionCreateModal()
    {
        $model = new Equipment();
        $model->loadDefaultValues();

        if (Yii::$app->request->isPost) {
            Yii::$app->response->format = Response::FORMAT_JSON;
            $result = $this->persistNewEquipment($model, Yii::$app->request->post());
            if ($result['success']) {
                return [
                    'success' => true,
                    'message' => $result['message'],
                    'equipment_id' => $result['equipment_id'],
                ];
            }

            return [
                'success' => false,
                'errors' => $result['errors'] ?? [],
                'message' => $result['message'],
            ];
        }

        return $this->renderAjax('_form', $this->getEquipmentFormViewParams($model, true));
    }

    /**
     * Редактирование техники в модальном окне (GET — форма, POST — JSON).
     */
    public function actionUpdateModal($id)
    {
        $model = $this->findModel((int) $id);
        $this->ensureCanEditEquipment($model);

        if (Yii::$app->request->isPost) {
            Yii::$app->response->format = Response::FORMAT_JSON;
            $result = $this->persistUpdatedEquipment($model, Yii::$app->request->post());
            if ($result['success']) {
                return [
                    'success' => true,
                    'message' => $result['message'],
                    'equipment_id' => $result['equipment_id'],
                ];
            }

            return [
                'success' => false,
                'errors' => $result['errors'] ?? [],
                'message' => $result['message'],
            ];
        }

        return $this->renderAjax('_form', $this->getEquipmentFormViewParams($model, true));
    }

    /**
     * @param array<string, mixed> $post
     * @return array{success: bool, message: string, equipment_id?: int, errors?: array}
     */
    private function persistNewEquipment(Equipment $model, array $post): array
    {
        if (!$model->load($post)) {
            return [
                'success' => false,
                'message' => 'Не удалось загрузить данные формы.',
                'errors' => $model->errors,
            ];
        }

        $this->applyOrgTechDescriptionFromPost($model);
        $partChar = is_array($post['PartChar'] ?? null) ? $post['PartChar'] : [];
        $this->syncMiscEquipmentDescriptionOnSave($model, $partChar);
        if (!$model->save()) {
            $firstErrors = $model->getFirstErrors();

            return [
                'success' => false,
                'message' => 'Не удалось сохранить технику'
                    . ($firstErrors ? ': ' . implode(' ', $firstErrors) : ''),
                'errors' => $model->errors,
            ];
        }

        $this->savePartCharValuesFromPost($model->id, $partChar);
        EquipHistory::log($model->id, 'create', null, [
            'inventory_number' => $model->inventory_number,
            'name' => $model->name,
        ]);
        AuditLog::log('equipment.create', 'equipment', $model->id, 'success');
        UserEquipmentCardService::ensureCardForUser((int) $model->responsible_user_id);

        return [
            'success' => true,
            'message' => 'Техника успешно добавлена.',
            'equipment_id' => (int) $model->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getEquipmentFormViewParams(Equipment $model, bool $isModal = false): array
    {
        $chars = [];
        if (!$model->isNewRecord) {
            $loaded = $this->loadPartCharValuesByEquipment([$model->id]);
            $chars = $loaded[$model->id] ?? [];
            unset($chars[EquipmentSecretService::KEY_PRINTER_PASSWORD]);
            $this->hydrateMiscCharsFromEquipment($model, $chars);
        }

        return [
            'model' => $model,
            'users' => ArrayHelper::map(
                Users::find()->orderBy(['full_name' => SORT_ASC])->all(),
                'id',
                static function (Users $u) {
                    return $u->getDisplayName();
                }
            ),
            'locations' => ArrayHelper::map(
                Location::find()->orderBy(['name' => SORT_ASC])->all(),
                'id',
                'name'
            ),
            'statuses' => DicEquipmentStatus::getList(),
            'equipmentTypes' => EquipmentTypes::getList(),
            'chars' => $chars,
            'cpuModels' => EquipmentCharCatalog::getDistinctCpuModels(),
            'ramModels' => EquipmentCharCatalog::getDistinctRamValues(),
            'osModels' => EquipmentCharCatalog::getDistinctOsValues(),
            'diskModels' => EquipmentCharCatalog::getDistinctDiskModels(),
            'supplierNames' => EquipmentCharCatalog::getDistinctSuppliers(),
            'ipAddresses' => EquipmentCharCatalog::getDistinctIpAddresses(),
            'upsBatteryModels' => EquipmentCharCatalog::getDistinctUpsBatteryModels(),
            'inventoryNumbers' => EquipmentCharCatalog::getDistinctInventoryNumbers(),
            'equipmentNames' => EquipmentCharCatalog::getDistinctEquipmentNames(),
            'screenDiagonalValues' => EquipmentCharCatalog::getDistinctScreenDiagonalValues(),
            'isModal' => $isModal,
            'photos' => $model->isNewRecord ? [] : $this->equipmentAttachmentService->getPhotoRows($model),
            'canEditPhotos' => $model->canEditPhotos(),
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{success: bool, message: string, equipment_id?: int, errors?: array}
     */
    private function persistUpdatedEquipment(Equipment $model, array $post): array
    {
        $preservedResponsible = $model->responsible_user_id;
        $preservedLocationId = $model->location_id;

        if (!$model->load($post)) {
            return [
                'success' => false,
                'message' => 'Не удалось загрузить данные формы.',
                'errors' => $model->errors,
            ];
        }

        $model->responsible_user_id = $preservedResponsible;
        $model->location_id = $preservedLocationId;
        $model->location_name = null;

        $this->applyOrgTechDescriptionFromPost($model);
        $partChar = is_array($post['PartChar'] ?? null) ? $post['PartChar'] : [];
        $this->syncMiscEquipmentDescriptionOnSave($model, $partChar);
        $oldStatus = $model->getOldAttribute('status_id');
        $oldLocation = $model->getOldAttribute('location_id');
        $oldResponsible = $model->getOldAttribute('responsible_user_id');

        if (!$model->save()) {
            $firstErrors = $model->getFirstErrors();

            return [
                'success' => false,
                'message' => 'Не удалось сохранить изменения'
                    . ($firstErrors ? ': ' . implode(' ', $firstErrors) : ''),
                'errors' => $model->errors,
            ];
        }

        $this->savePartCharValuesFromPost($model->id, $partChar);

        if (!EquipHistory::idsEqual($oldLocation, $model->location_id)) {
            EquipHistory::log($model->id, 'move', ['location_id' => $oldLocation], ['location_id' => $model->location_id]);
            UserEquipmentCardService::invalidateByUserId((int) $model->responsible_user_id);
        }
        if (!EquipHistory::idsEqual($oldResponsible, $model->responsible_user_id)) {
            EquipHistory::log(
                $model->id,
                $model->responsible_user_id ? 'assign' : 'unassign',
                ['responsible_user_id' => $oldResponsible],
                ['responsible_user_id' => $model->responsible_user_id]
            );
            UserEquipmentCardService::invalidateByUserId((int) $oldResponsible);
            UserEquipmentCardService::ensureCardForUser((int) $oldResponsible);
            UserEquipmentCardService::invalidateByUserId((int) $model->responsible_user_id);
            UserEquipmentCardService::ensureCardForUser((int) $model->responsible_user_id);
        }
        if (!EquipHistory::idsEqual($oldStatus, $model->status_id)) {
            EquipHistory::log($model->id, 'status_change', ['status_id' => $oldStatus], ['status_id' => $model->status_id]);
        }
        if (EquipHistory::idsEqual($oldStatus, $model->status_id)
            && EquipHistory::idsEqual($oldLocation, $model->location_id)
            && EquipHistory::idsEqual($oldResponsible, $model->responsible_user_id)) {
            EquipHistory::log($model->id, 'update', null, [
                'inventory_number' => $model->inventory_number,
                'name' => $model->name,
            ]);
        }

        AuditLog::log('equipment.update', 'equipment', $model->id, 'success');

        return [
            'success' => true,
            'message' => 'Данные техники обновлены.',
            'equipment_id' => (int) $model->id,
        ];
    }

    /**
     * Просмотр карточки актива.
     */
    public function actionView($id)
    {
        $model = $this->findModel((int) $id);
        $this->ensureCanAccessEquipment($model);

        return $this->redirect(['index', 'equipment' => $model->id]);
    }

    /**
     * Карточка техники для модального окна (GET — HTML).
     */
    public function actionViewModal($id)
    {
        $model = $this->findModel((int) $id);
        $this->ensureCanAccessEquipment($model);

        return $this->renderAjax('_view_content', array_merge(
            $this->getEquipmentViewParams($model),
            ['isModal' => true]
        ));
    }

    /**
     * Паспорт технического средства (HTML для печати или PDF через Dompdf).
     */
    public function actionPassport($id, $format = 'html')
    {
        $format = strtolower(trim((string) $format));
        if (!in_array($format, ['html', 'pdf'], true)) {
            $format = 'html';
        }

        $model = Equipment::find()
            ->where(['id' => (int) $id])
            ->with(['equipmentStatus', 'location', 'responsibleUser'])
            ->one();

        if ($model === null || $model->is_deleted) {
            throw new NotFoundHttpException('Техника не найдена.');
        }

        $this->ensureCanAccessEquipment($model);

        $charsLoaded = $this->loadPartCharValuesByEquipment([(int) $model->id]);
        $chars = $charsLoaded[(int) $model->id] ?? [];
        unset($chars[EquipmentSecretService::KEY_PRINTER_PASSWORD]);
        $this->hydrateMiscCharsFromEquipment($model, $chars);

        $isHost = $this->isHostEquipment($model);
        $isOnWarehouse = $this->isEquipmentOnWarehouse($model);
        $linkedComponentRows = [];
        if ($isHost && !$isOnWarehouse) {
            $linksByParent = $this->loadLinkedComponents([(int) $model->id]);
            $linkedComponents = $linksByParent[(int) $model->id] ?? ['monitor' => [], 'disk' => [], 'ups' => []];
            $linkedComponentRows = EquipmentCharCatalog::buildHostLinkedComponentsViewRows(
                $linkedComponents,
                $chars
            );
        }

        $history = EquipHistory::find()
            ->where(['equipment_id' => (int) $model->id])
            ->with('changedByUser')
            ->orderBy(['changed_at' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(15)
            ->all();

        $relatedTasks = $model->getTasks()
            ->with('status')
            ->orderBy(['created_at' => SORT_DESC])
            ->limit(10)
            ->all();

        $schema = Equipment::getTableSchema();
        $assetCode = ($schema !== null && isset($schema->columns['asset_code']))
            ? trim((string) ($model->getAttribute('asset_code') ?? ''))
            : '';

        $accountingCategoryCode = ($schema !== null && isset($schema->columns['accounting_category']))
            ? trim((string) ($model->getAttribute('accounting_category') ?? ''))
            : '';
        if ($accountingCategoryCode === '') {
            $accountingCategoryCode = Equipment::detectAccountingCategory($model->inventory_number);
        }
        $categoryLabels = Equipment::accountingCategoryLabels();
        $accountingCategoryLabel = $categoryLabels[$accountingCategoryCode]
            ?? ($accountingCategoryCode === Equipment::ACCOUNTING_CATEGORY_MC04 ? 'МЦ.04' : 'ОС');

        $barcodeValue = $assetCode !== ''
            ? $assetCode
            : (trim((string) ($model->inventory_number ?? '')) !== ''
                ? trim((string) $model->inventory_number)
                : ('UTS-' . (int) $model->id));

        $barcodeMarkup = $format === 'pdf'
            ? InventoryLabelService::renderCode128HtmlBars($barcodeValue, 11.5)
            : InventoryLabelService::renderCode128Svg($barcodeValue, 44);

        $canAccessArm = Yii::$app->user->identity !== null && Yii::$app->user->identity->canAccessArm();
        $generatedAt = date('d.m.Y H:i');
        $generatedBy = Yii::$app->user->identity ? Yii::$app->user->identity->getDisplayName() : '';

        $html = $this->renderPartial('passport', [
            'model' => $model,
            'format' => $format,
            'chars' => $chars,
            'isHost' => $isHost,
            'linkedComponentRows' => $linkedComponentRows,
            'history' => $history,
            'relatedTasks' => $relatedTasks,
            'assetCode' => $assetCode,
            'barcodeValue' => $barcodeValue,
            'barcodeMarkup' => $barcodeMarkup,
            'accountingCategoryCode' => $accountingCategoryCode,
            'accountingCategoryLabel' => $accountingCategoryLabel,
            'canAccessArm' => $canAccessArm,
            'generatedAt' => $generatedAt,
            'generatedBy' => $generatedBy,
        ]);

        AuditLog::log('equipment.passport', 'equipment', (int) $model->id, 'success', [
            'format' => $format,
        ]);

        if ($format === 'pdf') {
            $pdfBinary = $this->renderHtmlToPdf($html, 'A4', 'portrait');
            $filename = 'passport_' . (int) $model->id . '_' . date('Ymd') . '.pdf';

            return Yii::$app->response->sendContentAsFile($pdfBinary, $filename, [
                'mimeType' => 'application/pdf',
                'inline' => false,
            ]);
        }

        Yii::$app->response->format = Response::FORMAT_RAW;
        Yii::$app->response->headers->set('Content-Type', 'text/html; charset=UTF-8');

        return $html;
    }

    /**
     * @return array<string, mixed>
     */
    private function getEquipmentViewParams(Equipment $model): array
    {
        $chars = $this->loadPartCharValuesByEquipment([$model->id]);
        $charsForModel = $chars[$model->id] ?? [];
        $hasPrinterPassword = $this->equipmentSecretService->hasSecret(
            (int) $model->id,
            EquipmentSecretService::KEY_PRINTER_PASSWORD
        );
        if ($hasPrinterPassword) {
            $charsForModel[EquipmentSecretService::KEY_PRINTER_PASSWORD] = EquipmentSecretService::MASK_PLACEHOLDER;
        } else {
            unset($charsForModel[EquipmentSecretService::KEY_PRINTER_PASSWORD]);
        }
        $history = EquipHistory::find()
            ->where(['equipment_id' => $model->id])
            ->with('changedByUser')
            ->orderBy(['changed_at' => SORT_DESC])
            ->limit(50)
            ->all();

        $currentResponsible = $model->responsibleUser;
        $responsibleHistory = EquipHistory::buildResponsiblePeriods(
            (int) $model->id,
            $model->responsible_user_id !== null ? (int) $model->responsible_user_id : null,
            $currentResponsible ? $currentResponsible->getDisplayName() : null,
            $model->created_at ? (string) $model->created_at : null
        );

        $isHost = $this->isHostEquipment($model);
        $isOnWarehouse = $this->isEquipmentOnWarehouse($model);
        $linkedComponents = ['monitor' => [], 'disk' => [], 'ups' => []];
        $linkedComponentRows = [];
        if ($isHost && !$isOnWarehouse) {
            $linksByParent = $this->loadLinkedComponents([(int) $model->id]);
            $linkedComponents = $linksByParent[(int) $model->id] ?? $linkedComponents;
            $linkedComponentRows = EquipmentCharCatalog::buildHostLinkedComponentsViewRows(
                $linkedComponents,
                $charsForModel
            );
        }

        return [
            'model' => $model,
            'chars' => $charsForModel,
            'history' => $history,
            'responsibleHistory' => $responsibleHistory,
            'isHost' => $isHost,
            'isOnWarehouse' => $isOnWarehouse,
            'linkedComponents' => $linkedComponents,
            'linkedComponentRows' => $linkedComponentRows,
            'photos' => $this->equipmentAttachmentService->getPhotoRows($model),
            'canEditPhotos' => $model->canEditPhotos(),
            'hasPrinterPassword' => $hasPrinterPassword,
        ];
    }

    /**
     * Раскрытие зашифрованного пароля устройства для администратора с обязательной записью в аудит.
     */
    public function actionRevealSecret($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $response = Yii::$app->response;
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->headers->set('Pragma', 'no-cache');

        if (!Yii::$app->request->isPost) {
            throw new \yii\web\MethodNotAllowedHttpException('Разрешён только POST-запрос.');
        }
        if (!Yii::$app->user->identity || !Yii::$app->user->identity->isAdministrator()) {
            throw new \yii\web\ForbiddenHttpException('Доступ запрещён.');
        }

        $equipmentId = (int) $id;
        $model = $this->findModel($equipmentId);

        try {
            $value = $this->equipmentSecretService->getSecret(
                (int) $model->id,
                EquipmentSecretService::KEY_PRINTER_PASSWORD
            );
            AuditLog::log(
                'equipment.secret_reveal',
                'equipment',
                (int) $model->id,
                $value !== null ? 'success' : 'error',
                ['secret_key' => EquipmentSecretService::KEY_PRINTER_PASSWORD]
            );

            if ($value === null) {
                return ['success' => false, 'message' => 'Пароль не задан.'];
            }

            return ['success' => true, 'value' => $value];
        } catch (\Throwable $e) {
            Yii::error('ArmController::actionRevealSecret failed: ' . $e->getMessage(), __METHOD__);
            AuditLog::log(
                'equipment.secret_reveal',
                'equipment',
                (int) $model->id,
                'error',
                ['secret_key' => EquipmentSecretService::KEY_PRINTER_PASSWORD]
            );

            return ['success' => false, 'message' => 'Не удалось получить пароль устройства.'];
        }
    }

    public function actionUploadPhoto($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $model = $this->findModel((int) $id);
        $this->ensureCanEditEquipment($model);
        $files = UploadedFile::getInstancesByName('uploadPhotos');
        if ($files === []) {
            $single = UploadedFile::getInstanceByName('uploadPhotos');
            if ($single) {
                $files = [$single];
            }
        }

        return $this->equipmentAttachmentService->uploadPhotos($model, $files);
    }

    public function actionDeletePhoto($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $model = $this->findModel((int) $id);
        $this->ensureCanEditEquipment($model);
        $attachmentId = (int) Yii::$app->request->post('attachment_id', 0);

        return $this->equipmentAttachmentService->deletePhoto($model, $attachmentId);
    }

    public function actionDownloadPhoto($id, $attachmentId)
    {
        $model = $this->findModel((int) $id);
        $this->ensureCanAccessEquipment($model);
        $attachment = $this->findEquipmentPhoto($model, (int) $attachmentId);
        if (!$attachment->fileExists()) {
            throw new NotFoundHttpException('Файл не найден.');
        }
        $response = Yii::$app->response;
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response->sendFile($attachment->getFullPath(), $attachment->original_name);
    }

    public function actionPreviewPhoto($id, $attachmentId)
    {
        $model = $this->findModel((int) $id);
        $this->ensureCanAccessEquipment($model);
        $attachment = $this->findEquipmentPhoto($model, (int) $attachmentId);
        if (!$attachment->fileExists()) {
            throw new NotFoundHttpException('Файл не найден.');
        }

        $extension = strtolower((string) $attachment->file_extension);
        $mimeTypes = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
        ];
        $mimeType = $mimeTypes[$extension] ?? 'application/octet-stream';
        $response = Yii::$app->response;
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response->sendFile($attachment->getFullPath(), $attachment->original_name, ['inline' => true]);
    }

    private function findEquipmentPhoto(Equipment $model, int $attachmentId): DeskAttachments
    {
        if (!$this->equipmentAttachmentService->equipmentOwnsPhoto((int) $model->id, $attachmentId)) {
            throw new NotFoundHttpException('Фотография не найдена.');
        }
        $attachment = DeskAttachments::findOne($attachmentId);
        if ($attachment === null) {
            throw new NotFoundHttpException('Фотография не найдена.');
        }

        return $attachment;
    }

    /**
     * Редактирование карточки актива.
     */
    public function actionUpdate($id)
    {
        $model = $this->findModel((int) $id);
        $this->ensureCanEditEquipment($model);

        if (Yii::$app->request->isPost) {
            Yii::$app->response->format = Response::FORMAT_JSON;
            $result = $this->persistUpdatedEquipment($model, Yii::$app->request->post());
            if ($result['success']) {
                return $result;
            }

            Yii::$app->response->statusCode = 422;

            return [
                'success' => false,
                'errors' => $result['errors'] ?? [],
                'message' => $result['message'],
            ];
        }

        return $this->redirect(['index', 'edit' => $model->id]);
    }

    /**
     * Сохраняет значения характеристик из формы PartChar.
     * Маппинг: cpu->(ЦП,Модель), ram->(ОЗУ,Объём), disk->(Накопитель,Объём), monitor->(Монитор,Модель),
     * hostname->(ПК,Имя ПК), ip->(ПК,IP адрес), os->(ПК,ОС), model->(Монитор,Модель),
     * screen_diagonal->(Монитор,Диагональ экрана), monitor_inv->(Монитор,№ монитора),
     * ups_battery->(ИБП,Модель аккумулятора).
     */
    private function applyOrgTechDescriptionFromPost(Equipment $model): void
    {
        if (!EquipmentCharCatalog::isPrinterOrMfuType($model->resolveEquipmentTypeName())) {
            return;
        }

        if (Yii::$app->request->post('OrgTechSubmitted') === null) {
            return;
        }

        $orgTech = Yii::$app->request->post('OrgTech', []);
        if (!is_array($orgTech)) {
            $orgTech = [];
        }

        $code = trim((string) ($orgTech['cartridge_procurement'] ?? ''));
        if ($code !== 'yes' && $code !== 'no') {
            $code = '';
        }

        $model->description = EquipmentCharCatalog::buildPrinterDescription(
            $code,
            (string) ($model->description ?? '')
        );
    }

    private function savePartCharValuesFromPost(int $equipmentId, array $partChar): void
    {
        if (Yii::$app->request->post('PartCharDisksSubmitted') !== null
            || Yii::$app->request->post('PartCharDisks') !== null) {
            $this->saveDiskPartCharValuesFromPost($equipmentId);
            unset($partChar['disk']);
        }

        $equipment = Equipment::findOne($equipmentId);
        $typeName = $equipment ? $equipment->resolveEquipmentTypeName() : '';
        $isOrgTech = $equipment && EquipmentCharCatalog::isPrinterOrMfuType($typeName);
        $isScanner = $equipment && EquipmentCharCatalog::isScannerType($typeName);

        if (array_key_exists(EquipmentSecretService::KEY_PRINTER_PASSWORD, $partChar)) {
            $rawPassword = is_string($partChar[EquipmentSecretService::KEY_PRINTER_PASSWORD])
                ? trim($partChar[EquipmentSecretService::KEY_PRINTER_PASSWORD])
                : '';
            if ($rawPassword !== '' && $rawPassword !== EquipmentSecretService::MASK_PLACEHOLDER) {
                $this->equipmentSecretService->setSecret(
                    $equipmentId,
                    EquipmentSecretService::KEY_PRINTER_PASSWORD,
                    $rawPassword,
                    Yii::$app->user->isGuest ? null : (int) Yii::$app->user->id
                );
            } else {
                $this->equipmentSecretService->migratePlaintextCharIfPresent($equipmentId);
            }
            unset($partChar[EquipmentSecretService::KEY_PRINTER_PASSWORD]);
        } elseif ($isOrgTech) {
            $this->equipmentSecretService->migratePlaintextCharIfPresent($equipmentId);
        }

        $map = [
            'cpu' => ['ЦП', 'Модель'],
            'ram' => ['ОЗУ', 'Объём'],
            'monitor' => ['Монитор', 'Модель'],
            'hostname' => ['ПК', 'Имя ПК'],
            'ip' => $isOrgTech ? ['Принтер', 'IP адрес'] : ['ПК', 'IP адрес'],
            'os' => ['ПК', 'ОС'],
            'model' => ['Монитор', 'Модель'],
            'screen_diagonal' => ['Монитор', 'Диагональ экрана'],
            'monitor_inv' => ['Монитор', '№ монитора'],
            'ups_battery' => ['ИБП', 'Модель аккумулятора'],
            'ups_battery_replaced_at' => ['ИБП', 'Дата замены аккумулятора'],
            'ups_battery_service_life' => ['ИБП', 'Срок службы аккумулятора'],
            'cpu_count' => ['ЦП', 'Количество процессоров'],
            'misc_description' => ['Прочее', 'Описание'],
            'misc_ip' => ['Прочее', 'IP адрес'],
        ];
        if ($isOrgTech) {
            $map = array_merge($map, EquipmentCharCatalog::getPrinterMfuPartCharSaveMap());
            unset($map[EquipmentSecretService::KEY_PRINTER_PASSWORD]);
        }
        if ($isScanner) {
            $map = array_merge($map, EquipmentCharCatalog::getScannerPartCharSaveMap());
        }
        foreach ($partChar as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            $value = in_array($key, EquipmentCharCatalog::getMultilinePartCharFieldNames(), true)
                ? EquipmentCharCatalog::normalizeEquipmentComment($value)
                : trim($value);
            if ($value === '') {
                continue;
            }
            $m = $map[$key] ?? null;
            if (!$m) continue;
            $part = SprParts::find()->where(['name' => $m[0]])->one();
            $char = SprChars::find()->where(['name' => $m[1]])->one();
            if (!$part || !$char) continue;
            $existing = PartCharValues::findOne([
                'equipment_id' => $equipmentId,
                'part_id' => $part->id,
                'char_id' => $char->id,
            ]);
            if ($existing) {
                $existing->value_text = $value;
                $existing->save(false);
            } else {
                $pcv = new PartCharValues();
                $pcv->equipment_id = $equipmentId;
                $pcv->part_id = $part->id;
                $pcv->char_id = $char->id;
                $pcv->value_text = $value;
                $pcv->save(false);
            }
        }
    }

    /**
     * Сохранение накопителей: удаляет все старые записи «Накопитель» и пишет актуальный список.
     * Иначе при удалении диска остаются строки из импорта (часто с характеристикой «Модель»).
     */
    private function saveDiskPartCharValuesFromPost(int $equipmentId): void
    {
        $disksRaw = Yii::$app->request->post('PartCharDisks', []);
        if (!is_array($disksRaw)) {
            $disksRaw = [];
        }
        $value = EquipmentCharCatalog::joinDiskList($disksRaw);

        $part = SprParts::find()->where(['name' => 'Накопитель'])->one();
        if (!$part) {
            return;
        }

        $eqCol = $this->resolvePartCharEquipmentIdColumn();
        PartCharValues::deleteAll([
            $eqCol => $equipmentId,
            'part_id' => $part->id,
        ]);

        if ($value === '') {
            return;
        }

        $char = SprChars::find()->where(['name' => 'Модель'])->one()
            ?? SprChars::find()->where(['name' => 'Объём'])->one();
        if (!$char) {
            return;
        }

        $pcv = new PartCharValues();
        $pcv->setAttribute($eqCol, $equipmentId);
        $pcv->part_id = $part->id;
        $pcv->char_id = $char->id;
        $pcv->value_text = $value;
        $pcv->save(false);
    }

    private function resolvePartCharEquipmentIdColumn(): string
    {
        $schema = Yii::$app->db->getTableSchema('part_char_values', false);
        if ($schema && isset($schema->columns['equipment_id'])) {
            return 'equipment_id';
        }

        return 'id_arm';
    }

    /**
     * Получение информации о выбранных единицах техники для модального окна перезакрепления.
     * POST: ids[] (массив id оборудования)
     */
    public function actionGetSelectedInfo()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $ids = Yii::$app->request->post('ids', []);
        if (!is_array($ids)) {
            $ids = array_filter([(int) $ids]);
        }
        $ids = array_map('intval', array_filter($ids));
        if (empty($ids)) {
            return ['success' => false, 'message' => 'Не выбрано ни одной единицы техники.', 'data' => [], 'summary' => []];
        }

        $requestedIds = $ids;

        $equipment = Equipment::find()
            ->where(['id' => $ids])
            ->with(['responsibleUser', 'location', 'equipmentStatus'])
            ->all();

        $hostIds = [];
        foreach ($equipment as $eq) {
            if ($this->isHostEquipment($eq)) {
                $hostIds[] = (int) $eq->id;
            }
        }
        $linksByParent = $this->loadLinkedComponents($hostIds);
        $charsByEquipment = $this->loadPartCharValuesByEquipment($ids);

        $data = [];
        $responsibleUsers = [];
        $locations = [];
        $statuses = [];

        foreach ($equipment as $eq) {
            $isHost = $this->isHostEquipment($eq);
            $isOnWarehouse = $this->isEquipmentOnWarehouse($eq);
            $replaceKind = null;
            if (!$isOnWarehouse) {
                if ($isHost) {
                    $replaceKind = EquipmentReplacementService::KIND_HOST;
                } elseif (EquipmentKitHelper::isMonitorEquipment($eq)) {
                    $replaceKind = EquipmentReplacementService::KIND_MONITOR;
                } elseif (EquipmentKitHelper::isUpsEquipment($eq)) {
                    $replaceKind = EquipmentReplacementService::KIND_UPS;
                }
            }
            $item = [
                'id' => $eq->id,
                'inventory_number' => $eq->inventory_number,
                'name' => $eq->name,
                'equipment_type' => $eq->equipment_type,
                'responsible_user_id' => $eq->responsible_user_id,
                'responsible_user_name' => $eq->responsibleUser ? $eq->responsibleUser->getDisplayName() : null,
                'location_id' => $eq->location_id,
                'location_name' => $eq->location ? $eq->location->name : null,
                'status_id' => $eq->status_id,
                'status_name' => $eq->equipmentStatus ? $eq->equipmentStatus->status_name : null,
                'description' => (string) ($eq->description ?? ''),
                'is_host' => $isHost,
                'is_component' => !$isHost && $this->isLinkableComponentEquipment($eq),
                'is_on_warehouse' => $isOnWarehouse,
                'replace_kind' => $replaceKind,
                'linked_components' => $isHost
                    ? $this->enrichLinkedComponentsWithEquipmentDetails(
                        $linksByParent[(int) $eq->id] ?? ['monitor' => [], 'disk' => [], 'ups' => []]
                    )
                    : ['monitor' => [], 'disk' => [], 'ups' => []],
            ];
            if ($isHost) {
                $chars = $charsByEquipment[(int) $eq->id] ?? [];
                $item['hostname'] = $chars['hostname'] ?? '';
                $item['ip'] = $chars['ip'] ?? '';
            }
            $data[] = $item;

            if ($eq->responsible_user_id) {
                $responsibleUsers[$eq->responsible_user_id] = $eq->responsibleUser ? $eq->responsibleUser->getDisplayName() : null;
            }
            if ($eq->location_id) {
                $locations[$eq->location_id] = $eq->location ? $eq->location->name : null;
            }
            if ($eq->status_id) {
                $statuses[$eq->status_id] = $eq->equipmentStatus ? $eq->equipmentStatus->status_name : null;
            }
        }

        $summary = [
            'total' => count($data),
            'unique_responsible_users' => count($responsibleUsers),
            'unique_locations' => count($locations),
            'unique_statuses' => count($statuses),
            'has_responsible' => count(array_filter($data, function($item) { return $item['responsible_user_id'] !== null; })),
            'without_responsible' => count(array_filter($data, function($item) { return $item['responsible_user_id'] === null; })),
        ];

        return [
            'success' => true,
            'ids' => $requestedIds,
            'data' => $data,
            'summary' => $summary,
        ];
    }

    /**
     * Массовое/одиночное переназначение техники (пользователь, локация, статус).
     * POST: ids[] (массив id оборудования), responsible_user_id?, location_id?, status_id?
     */
    public function actionReassign()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $ids = Yii::$app->request->post('ids', []);
        if (!is_array($ids)) {
            $ids = array_filter([(int) $ids]);
        }
        $ids = array_map('intval', array_filter($ids));
        if (empty($ids)) {
            return ['success' => false, 'message' => 'Не выбрано ни одной единицы техники.'];
        }

        $operationMode = (string) Yii::$app->request->post('operation_mode', 'reassign');
        if ($operationMode === 'move_component') {
            if (empty($ids)) {
                return [
                    'success' => false,
                    'message' => 'Для переноса выберите один или несколько мониторов/ИБП.',
                ];
            }
            foreach ($ids as $moveId) {
                $moveEquipment = Equipment::find()
                    ->where(['id' => (int) $moveId])
                    ->with('equipmentStatus')
                    ->one();
                if (!$moveEquipment || $moveEquipment->is_deleted || $moveEquipment->is_archived) {
                    return ['success' => false, 'message' => 'Оборудование для переноса не найдено (id=' . (int) $moveId . ').'];
                }
                if ($this->isEquipmentFinalStatus($moveEquipment)) {
                    return ['success' => false, 'message' => 'Операции со списанным оборудованием запрещены.'];
                }
                if ($this->isHostEquipment($moveEquipment)) {
                    return [
                        'success' => false,
                        'message' => 'При переносе с ПК укажите в форме, какой монитор или ИБП переносится.',
                    ];
                }
                if (!$this->isLinkableComponentEquipment($moveEquipment)) {
                    return [
                        'success' => false,
                        'message' => 'Перенос компонента доступен только для мониторов и ИБП.',
                    ];
                }
            }
        } elseif ($operationMode === 'replace_from_warehouse') {
            if (count($ids) !== 1) {
                return [
                    'success' => false,
                    'message' => 'Для замены со склада выберите одну единицу техники в таблице.',
                ];
            }
            $replacementId = (int) Yii::$app->request->post('replacement_equipment_id', 0);
            $replacedStatusId = (int) Yii::$app->request->post('replaced_status_id', 0);
            $oldWarehouseLocationId = (int) Yii::$app->request->post('location_id', 0);
            $changeDescription = Yii::$app->request->post('replaced_description_changed') === '1';
            $replacedDescription = $changeDescription
                ? (string) Yii::$app->request->post('replaced_description', '')
                : null;
            $applyNetworkProfile = Yii::$app->request->post('network_profile_changed') === '1';
            $hostname = $applyNetworkProfile
                ? trim((string) Yii::$app->request->post('hostname', ''))
                : null;
            $ipAddress = $applyNetworkProfile
                ? trim((string) Yii::$app->request->post('ip', ''))
                : null;
            $service = new EquipmentReplacementService();

            return $service->replace(
                (int) $ids[0],
                $replacementId,
                $replacedStatusId,
                $oldWarehouseLocationId > 0 ? $oldWarehouseLocationId : null,
                $changeDescription,
                $replacedDescription,
                $applyNetworkProfile,
                $hostname,
                $ipAddress
            );
        } elseif ($operationMode === 'issue_from_warehouse') {
            if (count($ids) !== 1) {
                return [
                    'success' => false,
                    'message' => 'Для выдачи со склада выберите один системный блок в таблице.',
                ];
            }
            $componentId = (int) Yii::$app->request->post('issued_equipment_id', 0);
            $kind = (string) Yii::$app->request->post('issue_kind', 'monitor');
            $service = new KitIssuanceService();

            return $service->issueComponentToHost((int) $ids[0], $componentId, $kind);
        } elseif ($operationMode === 'move_to_warehouse') {
            if (empty($ids)) {
                return ['success' => false, 'message' => 'Не выбрано оборудование для перемещения на склад.'];
            }
            $warehouseLocationsById = $this->parseLocationsPost(Yii::$app->request->post('warehouse_locations', []));
            $legacyWarehouseLocationId = (int) Yii::$app->request->post('location_id', 0);
            if ($warehouseLocationsById === [] && $legacyWarehouseLocationId > 0) {
                foreach ($ids as $id) {
                    $warehouseLocationsById[(int) $id] = $legacyWarehouseLocationId;
                }
            }
            foreach ($ids as $id) {
                $equipmentId = (int) $id;
                if ($equipmentId <= 0 || empty($warehouseLocationsById[$equipmentId])) {
                    return ['success' => false, 'message' => 'Для каждой единицы техники укажите склад назначения.'];
                }
                if (!$this->isWarehouseLocationId((int) $warehouseLocationsById[$equipmentId])) {
                    return ['success' => false, 'message' => 'Выбранное помещение не является складом.'];
                }
            }
            $statusesById = $this->parseLocationsPost(Yii::$app->request->post('warehouse_statuses', []));
            $descriptionsById = $this->parseDescriptionsPost(Yii::$app->request->post('warehouse_descriptions', []));

            return $this->applyMoveToWarehouse($ids, $warehouseLocationsById, $statusesById, $descriptionsById);
        } else {
            $ids = $this->expandReassignIdsWithLinkedComponents($ids, $operationMode);
        }
        $responsibleUserId = Yii::$app->request->post('responsible_user_id');
        $locationId = Yii::$app->request->post('location_id');
        $statusId = Yii::$app->request->post('status_id');
        $responsibleUsersById = $this->parseResponsibleUsersPost(Yii::$app->request->post('responsible_users', []));
        $responsibleUsersChanged = Yii::$app->request->post('responsible_users_changed') === '1';
        if ($responsibleUsersChanged && $responsibleUsersById !== []) {
            $responsibleUsersById = $this->expandResponsibleUsersWithLinkedComponents($responsibleUsersById);
        }
        $locationsById = $this->parseLocationsPost(Yii::$app->request->post('locations', []));
        $locationsChanged = Yii::$app->request->post('locations_changed') === '1';
        if ($locationsChanged && $locationsById !== []) {
            $locationsById = $this->expandLocationsWithLinkedComponents($locationsById);
        }
        // Обычное переназначение: смена статуса не поддерживается
        if ($operationMode === 'reassign') {
            $statusId = null;
        }
        $dismissalTargetUserId = Yii::$app->request->post('dismissal_target_user_id');
        $sendToWarehouse = (bool) Yii::$app->request->post('dismissal_to_warehouse', false);
        $targetSystemBlockId = Yii::$app->request->post('target_system_block_id');
        $linkType = (string) Yii::$app->request->post('link_type', '');
        $linkAction = (string) Yii::$app->request->post('link_action', 'attach');
        if (!in_array($linkAction, ['attach', 'detach'], true)) {
            $linkAction = 'attach';
        }

        $updated = 0;
        $responsibleUserChanged = 0;
        $locationChanged = 0;
        $statusChanged = 0;
        $networkProfileChanged = 0;
        $errors = [];
        $networkProfiles = Yii::$app->request->post('network_profiles', []);
        if (!is_array($networkProfiles)) {
            $networkProfiles = [];
        }
        $networkProfileSubmitted = Yii::$app->request->post('network_profile_changed') === '1';
        // Совместимость со старым одиночным форматом
        if ($networkProfiles === [] && $networkProfileSubmitted) {
            $legacyHostId = (int) Yii::$app->request->post('network_host_id', 0);
            if ($legacyHostId > 0) {
                $networkProfiles[$legacyHostId] = [
                    'hostname' => trim((string) Yii::$app->request->post('hostname', '')),
                    'ip' => trim((string) Yii::$app->request->post('ip', '')),
                ];
            }
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            foreach ($ids as $id) {
                $model = Equipment::find()
                    ->where(['id' => (int) $id])
                    ->with('equipmentStatus')
                    ->one();
                if (!$model || $model->is_deleted || $model->is_archived) {
                    $errors[] = ['equipment_id' => $id, 'message' => 'Оборудование не найдено или недоступно'];
                    continue;
                }
                if ($this->isEquipmentFinalStatus($model)) {
                    $errors[] = ['equipment_id' => $id, 'message' => 'Операции со списанным оборудованием запрещены'];
                    continue;
                }
                $changed = false;
                $oldResponsible = (int) $model->responsible_user_id;

                if ($operationMode === 'dismissal') {
                    if ($sendToWarehouse) {
                        if ($locationId !== null && $locationId !== '' && (int) $model->location_id !== (int) $locationId) {
                            $oldLoc = $model->location_id;
                            $model->location_id = (int) $locationId;
                            EquipHistory::log($model->id, 'move', ['location_id' => $oldLoc], ['location_id' => $model->location_id], 'dismissal_to_warehouse');
                            $locationChanged++;
                            $changed = true;
                        }
                        if ($model->responsible_user_id !== null) {
                            $model->responsible_user_id = null;
                            EquipHistory::log($model->id, 'unassign', ['responsible_user_id' => $oldResponsible], ['responsible_user_id' => null], 'dismissal_to_warehouse');
                            $responsibleUserChanged++;
                            $changed = true;
                        }
                    } elseif ($dismissalTargetUserId !== null && $dismissalTargetUserId !== '') {
                        $newUser = (int) $dismissalTargetUserId;
                        if ((int) $model->responsible_user_id !== $newUser) {
                            $model->responsible_user_id = $newUser;
                            EquipHistory::log($model->id, 'assign', ['responsible_user_id' => $oldResponsible], ['responsible_user_id' => $newUser], 'dismissal_transfer');
                            $responsibleUserChanged++;
                            $changed = true;
                        }
                        if ($locationId !== null && $locationId !== '' && (int) $model->location_id !== (int) $locationId) {
                            $oldLoc = $model->location_id;
                            $model->location_id = (int) $locationId;
                            EquipHistory::log($model->id, 'move', ['location_id' => $oldLoc], ['location_id' => $model->location_id], 'dismissal_transfer');
                            $locationChanged++;
                            $changed = true;
                        }
                    }
                } else {
                    $equipmentId = (int) $model->id;
                    if ($responsibleUsersChanged && array_key_exists($equipmentId, $responsibleUsersById)) {
                        $newUser = $responsibleUsersById[$equipmentId];
                        if (!EquipHistory::idsEqual($model->responsible_user_id, $newUser)) {
                            $model->responsible_user_id = $newUser;
                            EquipHistory::log($model->id, $model->responsible_user_id ? 'assign' : 'unassign', ['responsible_user_id' => $oldResponsible], ['responsible_user_id' => $model->responsible_user_id]);
                            $changed = true;
                            $responsibleUserChanged++;
                        }
                    } elseif (!$responsibleUsersChanged && $responsibleUserId !== null && $responsibleUserId !== '') {
                        $newUser = ($responsibleUserId === '' || $responsibleUserId === '0') ? null : (int) $responsibleUserId;
                        if (!EquipHistory::idsEqual($model->responsible_user_id, $newUser)) {
                            $model->responsible_user_id = $newUser;
                            EquipHistory::log($model->id, $model->responsible_user_id ? 'assign' : 'unassign', ['responsible_user_id' => $oldResponsible], ['responsible_user_id' => $model->responsible_user_id]);
                            $changed = true;
                            $responsibleUserChanged++;
                        }
                    }
                    if ($locationsChanged && array_key_exists($equipmentId, $locationsById)) {
                        $newLoc = $locationsById[$equipmentId];
                        if ($newLoc !== null && !EquipHistory::idsEqual($model->location_id, $newLoc)) {
                            $oldLoc = $model->location_id;
                            $model->location_id = $newLoc;
                            EquipHistory::log($model->id, 'move', ['location_id' => $oldLoc], ['location_id' => $model->location_id]);
                            $changed = true;
                            $locationChanged++;
                        }
                    } elseif (!$locationsChanged && $locationId !== null && $locationId !== '') {
                        $newLoc = (int) $locationId;
                        if (!EquipHistory::idsEqual($model->location_id, $newLoc)) {
                            $oldLoc = $model->location_id;
                            $model->location_id = $newLoc;
                            EquipHistory::log($model->id, 'move', ['location_id' => $oldLoc], ['location_id' => $model->location_id]);
                            $changed = true;
                            $locationChanged++;
                        }
                    }
                    if ($operationMode !== 'reassign' && $statusId !== null && $statusId !== '') {
                        $newStatus = (int) $statusId;
                        if (!EquipHistory::idsEqual($model->status_id, $newStatus)) {
                            $oldStatus = $model->status_id;
                            $model->status_id = $newStatus;
                            EquipHistory::log($model->id, 'status_change', ['status_id' => $oldStatus], ['status_id' => $model->status_id]);
                            $changed = true;
                            $statusChanged++;
                        }
                    }
                }

                if ($changed) {
                    if ($model->save(false)) {
                        $updated++;
                        AuditLog::log('equipment.reassign', 'equipment', $model->id, 'success', ['mode' => $operationMode]);
                        UserEquipmentCardService::invalidateByUserId($oldResponsible);
                        UserEquipmentCardService::ensureCardForUser($oldResponsible);
                        UserEquipmentCardService::invalidateByUserId((int) $model->responsible_user_id);
                        UserEquipmentCardService::ensureCardForUser((int) $model->responsible_user_id);
                    } else {
                        $errors[] = ['equipment_id' => $id, 'message' => 'Ошибка при сохранении'];
                    }
                }
            }

            if ($operationMode === 'move_component') {
                $this->applyMoveComponentLinkAction(
                    $ids,
                    $linkAction,
                    $linkType,
                    $targetSystemBlockId,
                    $updated
                );
            }

            if ($operationMode === 'reassign' && $networkProfileSubmitted && $networkProfiles !== []) {
                foreach ($networkProfiles as $rawHostId => $profile) {
                    if (!is_array($profile)) {
                        continue;
                    }
                    $hostId = (int) $rawHostId;
                    $hostname = trim((string) ($profile['hostname'] ?? ''));
                    $ipAddress = trim((string) ($profile['ip'] ?? ''));
                    if ($hostId <= 0 || ($hostname === '' && $ipAddress === '')) {
                        continue;
                    }
                    $networkProfileChanged += $this->applyReassignHostNetworkProfile(
                        $hostId,
                        $hostname,
                        $ipAddress
                    );
                }
            }

            $transaction->commit();
        } catch (\DomainException $e) {
            $transaction->rollBack();
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('ArmController::actionReassign failed: ' . $e->getMessage(), __METHOD__);
            return ['success' => false, 'message' => 'Ошибка операции переназначения.'];
        }

        $updated += $networkProfileChanged;

        if ($updated === 0 && $errors !== []) {
            return [
                'success' => false,
                'message' => (string) ($errors[0]['message'] ?? 'Не удалось выполнить операцию переназначения.'),
                'updated' => 0,
                'details' => [
                    'responsible_user_changed' => $responsibleUserChanged,
                    'location_changed' => $locationChanged,
                    'status_changed' => $statusChanged,
                    'network_profile_changed' => $networkProfileChanged,
                    'errors' => $errors,
                ],
            ];
        }

        return [
            'success' => true,
            'message' => "Обновлено единиц техники: {$updated} из " . count($ids),
            'updated' => $updated,
            'details' => [
                'responsible_user_changed' => $responsibleUserChanged,
                'location_changed' => $locationChanged,
                'status_changed' => $statusChanged,
                'network_profile_changed' => $networkProfileChanged,
                'errors' => $errors,
            ],
        ];
    }

    private function applyReassignHostNetworkProfile(int $hostId, string $hostname, string $ipAddress): int
    {
        $host = Equipment::findOne($hostId);
        if ($host === null || $host->is_deleted || $host->is_archived || !$this->isHostEquipment($host)) {
            return 0;
        }

        $partChar = [];
        if ($hostname !== '') {
            $partChar['hostname'] = $hostname;
        }
        if ($ipAddress !== '') {
            $partChar['ip'] = $ipAddress;
        }
        if ($partChar === []) {
            return 0;
        }

        (new EquipmentPartCharService())->savePartCharValues(
            $hostId,
            $partChar,
            $host->resolveEquipmentTypeName()
        );
        AuditLog::log('equipment.reassign', 'equipment', $hostId, 'success', [
            'mode' => 'reassign',
            'network_profile' => true,
        ]);

        return 1;
    }

    /**
     * @param mixed $raw
     * @return array<int, int>
     */
    private function parseLocationsPost($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $equipmentId => $locationValue) {
            $id = (int) $equipmentId;
            if ($id <= 0) {
                continue;
            }
            $value = is_scalar($locationValue) ? trim((string) $locationValue) : '';
            if ($value === '' || $value === '0') {
                continue;
            }
            $out[$id] = (int) $value;
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return array<int, string>
     */
    private function parseDescriptionsPost($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $equipmentId => $descriptionValue) {
            $id = (int) $equipmentId;
            if ($id <= 0) {
                continue;
            }
            $out[$id] = is_scalar($descriptionValue) ? (string) $descriptionValue : '';
        }

        return $out;
    }

    /**
     * Для переназначения ПК распространяет помещение на привязанные мониторы и ИБП.
     *
     * @param array<int, int> $locationsById
     * @return array<int, int>
     */
    private function expandLocationsWithLinkedComponents(array $locationsById): array
    {
        if ($locationsById === [] || Yii::$app->db->getTableSchema('equipment_links', false) === null) {
            return $locationsById;
        }

        $hostIds = [];
        foreach (array_keys($locationsById) as $equipmentId) {
            $equipment = Equipment::findOne((int) $equipmentId);
            if ($equipment !== null && $this->isHostEquipment($equipment)) {
                $hostIds[] = (int) $equipmentId;
            }
        }
        if ($hostIds === []) {
            return $locationsById;
        }

        $links = EquipmentLink::find()
            ->select(['parent_equipment_id', 'child_equipment_id'])
            ->where(['parent_equipment_id' => $hostIds])
            ->asArray()
            ->all();
        if ($links === []) {
            return $locationsById;
        }

        $childIds = array_values(array_unique(array_map(static fn(array $row): int => (int) $row['child_equipment_id'], $links)));
        $activeChildIds = Equipment::find()
            ->select('id')
            ->where(['id' => $childIds, 'is_deleted' => false, 'is_archived' => false])
            ->column();
        $activeChildIds = array_map('intval', $activeChildIds);
        if ($activeChildIds === []) {
            return $locationsById;
        }

        $activeChildSet = array_fill_keys($activeChildIds, true);
        foreach ($links as $link) {
            $parentId = (int) $link['parent_equipment_id'];
            $childId = (int) $link['child_equipment_id'];
            if (!isset($activeChildSet[$childId]) || !array_key_exists($parentId, $locationsById)) {
                continue;
            }
            if (!array_key_exists($childId, $locationsById)) {
                $locationsById[$childId] = $locationsById[$parentId];
            }
        }

        return $locationsById;
    }

    /**
     * @param mixed $raw
     * @return array<int, int|null>
     */
    private function parseResponsibleUsersPost($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $equipmentId => $userValue) {
            $id = (int) $equipmentId;
            if ($id <= 0) {
                continue;
            }
            $value = is_scalar($userValue) ? trim((string) $userValue) : '';
            if ($value === '') {
                continue;
            }
            $out[$id] = ($value === '0') ? null : (int) $value;
        }

        return $out;
    }

    /**
     * Для переназначения ПК распространяет ответственного на привязанные мониторы и ИБП.
     *
     * @param array<int, int|null> $responsibleUsersById
     * @return array<int, int|null>
     */
    private function expandResponsibleUsersWithLinkedComponents(array $responsibleUsersById): array
    {
        if ($responsibleUsersById === [] || Yii::$app->db->getTableSchema('equipment_links', false) === null) {
            return $responsibleUsersById;
        }

        $hostIds = [];
        foreach (array_keys($responsibleUsersById) as $equipmentId) {
            $equipment = Equipment::findOne((int) $equipmentId);
            if ($equipment !== null && $this->isHostEquipment($equipment)) {
                $hostIds[] = (int) $equipmentId;
            }
        }
        if ($hostIds === []) {
            return $responsibleUsersById;
        }

        $links = EquipmentLink::find()
            ->select(['parent_equipment_id', 'child_equipment_id'])
            ->where(['parent_equipment_id' => $hostIds])
            ->asArray()
            ->all();
        if ($links === []) {
            return $responsibleUsersById;
        }

        $childIds = array_values(array_unique(array_map(static fn(array $row): int => (int) $row['child_equipment_id'], $links)));
        $activeChildIds = Equipment::find()
            ->select('id')
            ->where(['id' => $childIds, 'is_deleted' => false, 'is_archived' => false])
            ->column();
        $activeChildIds = array_map('intval', $activeChildIds);
        if ($activeChildIds === []) {
            return $responsibleUsersById;
        }

        $activeChildSet = array_fill_keys($activeChildIds, true);
        foreach ($links as $link) {
            $parentId = (int) $link['parent_equipment_id'];
            $childId = (int) $link['child_equipment_id'];
            if (!isset($activeChildSet[$childId]) || !array_key_exists($parentId, $responsibleUsersById)) {
                continue;
            }
            if (!array_key_exists($childId, $responsibleUsersById)) {
                $responsibleUsersById[$childId] = $responsibleUsersById[$parentId];
            }
        }

        return $responsibleUsersById;
    }

    /**
     * Список техники на складе для замены (СБ / монитор / ИБП).
     * GET: kind=host|monitor|ups, warehouse_location_id?, match_equipment_id?
     */
    public function actionReplaceOptions()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $kind = (string) Yii::$app->request->get('kind', '');
        $warehouseLocationId = (int) Yii::$app->request->get('warehouse_location_id', 0);
        $matchEquipmentId = (int) Yii::$app->request->get('match_equipment_id', 0);
        $service = new EquipmentReplacementService();

        return $service->getWarehouseOptions(
            $kind,
            $warehouseLocationId > 0 ? $warehouseLocationId : null,
            $matchEquipmentId > 0 ? $matchEquipmentId : null
        );
    }

    public function actionSystemBlocks()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        try {
            $userId = (int) Yii::$app->request->get('user_id', 0);
            $q = trim((string) Yii::$app->request->get('q', ''));

            $query = Equipment::find()
                ->alias('e')
                ->leftJoin(['loc' => Location::tableName()], 'loc.id = e.location_id')
                ->select([
                    'e.id',
                    'e.name',
                    'e.inventory_number',
                    'e.serial_number',
                    'e.location_id',
                    'location_name' => 'loc.name',
                ])
                ->where(['e.is_deleted' => false, 'e.is_archived' => false]);

            $hostCondition = $this->buildHostEquipmentSqlCondition('e', EquipmentTypes::usesDictionary() ? 'et' : null);
            if (EquipmentTypes::usesDictionary()) {
                $query->leftJoin(['et' => 'equipment_types'], 'et.id = e.equipment_type_id');
            }
            $query->andWhere($hostCondition);

            if ($userId > 0) {
                $query->andWhere(['e.responsible_user_id' => $userId]);
            }
            if ($q !== '') {
                $query->andWhere(['or',
                    ['ilike', 'e.name', $q],
                    ['ilike', 'e.inventory_number', $q],
                    ['ilike', 'e.serial_number', $q],
                    ['ilike', 'loc.name', $q],
                ]);
            }

            $rows = $query->orderBy(['e.name' => SORT_ASC])->limit(200)->asArray()->all();
            return ['success' => true, 'data' => $rows];
        } catch (\Throwable $e) {
            Yii::error('actionSystemBlocks failed: ' . $e->getMessage(), __METHOD__);
            return ['success' => false, 'message' => 'Не удалось загрузить список системных блоков', 'data' => []];
        }
    }

    /**
     * Подсказка помещения для обычного переназначения: наиболее частое location_id среди техники пользователя.
     */
    public function actionUserPrimaryLocation()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $userId = (int) Yii::$app->request->get('user_id', 0);
        if ($userId <= 0) {
            return ['success' => true, 'location_id' => null];
        }
        try {
            $row = (new \yii\db\Query())
                ->from(['e' => Equipment::tableName()])
                ->select(['e.location_id', 'cnt' => 'COUNT(*)'])
                ->where([
                    'e.responsible_user_id' => $userId,
                    'e.is_deleted' => false,
                ])
                ->andWhere(['not', ['e.location_id' => null]])
                ->groupBy(['e.location_id'])
                ->orderBy(['cnt' => SORT_DESC, 'e.location_id' => SORT_ASC])
                ->limit(1)
                ->one();
            $locId = $row && isset($row['location_id']) ? (int) $row['location_id'] : null;
            return ['success' => true, 'location_id' => $locId ?: null];
        } catch (\Throwable $e) {
            Yii::error('actionUserPrimaryLocation failed: ' . $e->getMessage(), __METHOD__);
            return ['success' => false, 'location_id' => null, 'message' => 'Не удалось определить помещение'];
        }
    }

    /**
     * Монитор или ИБП как отдельная единица учёта (переносимый компонент).
     */
    private function isLinkableComponentEquipment(Equipment $equipment): bool
    {
        if ($this->isHostEquipment($equipment)) {
            return false;
        }

        $name = mb_strtolower(trim((string) $equipment->name), 'UTF-8');
        $typeLower = mb_strtolower(trim((string) $equipment->equipment_type), 'UTF-8');
        foreach (['монитор', 'monitor', 'ибп', 'ups'] as $pattern) {
            if ($typeLower !== '' && mb_strpos($typeLower, $pattern, 0, 'UTF-8') !== false) {
                return true;
            }
            if ($name !== '' && mb_strpos($name, $pattern, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * ПК/хост, к которому можно привязать монитор, диск, ИБП.
     */
    private function isHostEquipment(Equipment $equipment): bool
    {
        $type = trim((string) $equipment->equipment_type);
        if (in_array($type, $this->getPeripheralEquipmentTypes(), true)) {
            return false;
        }
        if (in_array($type, $this->getKitHostEquipmentTypes(), true)) {
            return true;
        }

        $name = mb_strtolower(trim((string) $equipment->name), 'UTF-8');
        $typeLower = mb_strtolower($type, 'UTF-8');
        foreach ($this->getHostEquipmentLabelPatterns() as $pattern) {
            if ($typeLower !== '' && mb_strpos($typeLower, $pattern, 0, 'UTF-8') !== false) {
                return true;
            }
            if ($name !== '' && mb_strpos($name, $pattern, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Колонка «Тип/Название техники» на вкладке «Вся техника»: тип, затем наименование.
     */
    private function formatEquipmentTypeAndNameForGrid(Equipment $equipment): string
    {
        $type = trim((string) ($equipment->resolveEquipmentTypeName() ?? ''));
        $name = trim((string) ($equipment->name ?? ''));
        if (EquipmentCharCatalog::isMiscType($type)) {
            return $name !== '' ? $name : $type;
        }
        if ($type !== '' && $name !== '') {
            return $type . ' · ' . $name;
        }
        if ($name !== '') {
            return $name;
        }

        return $type;
    }

    /**
     * Дата закупки для грида и экспорта (дд.мм.гггг).
     */
    private function formatPurchaseDateForGrid(Equipment $equipment): string
    {
        $raw = $equipment->purchase_date;
        if ($raw === null || trim((string) $raw) === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable(trim((string) $raw)))->format('d.m.Y');
        } catch (\Exception $e) {
            return trim((string) $raw);
        }
    }

    /**
     * Столбец «Описание» для типа «Прочее» — из part_char с запасным вариантом из equipment.description.
     *
     * @param array<string, string> $chars
     */
    private function formatMiscDescriptionForGrid(Equipment $equipment, array $chars): string
    {
        $fromChars = EquipmentCharCatalog::normalizeEquipmentComment($chars['misc_description'] ?? '');
        if ($fromChars !== '') {
            return $fromChars;
        }

        if (!EquipmentCharCatalog::isMiscType($equipment->resolveEquipmentTypeName())) {
            return '';
        }

        return EquipmentCharCatalog::normalizeEquipmentComment($equipment->description);
    }

    /**
     * При открытии формы «Прочее» подставляет комментарий из equipment.description, если в part_char пусто.
     *
     * @param array<string, string> $chars
     */
    private function hydrateMiscCharsFromEquipment(Equipment $model, array &$chars): void
    {
        if (!EquipmentCharCatalog::isMiscType($model->resolveEquipmentTypeName())) {
            return;
        }

        if (EquipmentCharCatalog::normalizeEquipmentComment($chars['misc_description'] ?? '') !== '') {
            return;
        }

        $desc = EquipmentCharCatalog::normalizeEquipmentComment($model->description);
        if ($desc !== '') {
            $chars['misc_description'] = $desc;
        }
    }

    /**
     * Сохраняет комментарий «Прочее» только в part_char (без дублирования в equipment.description).
     *
     * @param array<string, mixed> $partChar
     */
    private function syncMiscEquipmentDescriptionOnSave(Equipment $model, array &$partChar): void
    {
        if (!EquipmentCharCatalog::isMiscType($model->resolveEquipmentTypeName())) {
            return;
        }

        $comment = EquipmentCharCatalog::normalizeEquipmentComment($partChar['misc_description'] ?? '');
        if ($comment === '') {
            $comment = EquipmentCharCatalog::normalizeEquipmentComment($model->description);
        }

        if ($comment === '') {
            $partChar['misc_description'] = '';
            $model->description = null;

            return;
        }

        $partChar['misc_description'] = $comment;
        $model->description = null;
    }

    /**
     * Столбец «IP адрес» — ПК, принтер/МФУ, тип «Прочее».
     *
     * @param array<string, string> $chars
     */
    private function formatIpForGrid(Equipment $equipment, array $chars): string
    {
        if (EquipmentCharCatalog::isMiscType($equipment->resolveEquipmentTypeName())) {
            return trim((string) ($chars['misc_ip'] ?? ''));
        }

        return trim((string) ($chars['ip'] ?? ''));
    }

    /**
     * Столбец «Комментарий» — «Другая техника» у ПК; у принтера/МФУ — примечание без строки про картриджи;
     * у типа «Прочее» — из part_char; у монитора/ИБП и пр. — equipment.description.
     *
     * @param array<string, string> $chars
     */
    private function formatOtherTechForGrid(Equipment $equipment, array $chars = []): string
    {
        $type = $equipment->resolveEquipmentTypeName();
        if (EquipmentCharCatalog::isPrinterOrMfuType($type)) {
            return EquipmentCharCatalog::formatPrinterComment($equipment->description);
        }
        if (EquipmentCharCatalog::isMiscType($type)) {
            return $this->formatMiscDescriptionForGrid($equipment, $chars);
        }

        return EquipmentCharCatalog::normalizeEquipmentComment($equipment->description);
    }

    /**
     * Столбец «Закупка картриджей» — только принтер и МФУ.
     */
    private function formatCartridgeProcurementForGrid(Equipment $equipment): string
    {
        if (!EquipmentCharCatalog::isPrinterOrMfuType($equipment->resolveEquipmentTypeName())) {
            return '';
        }

        return EquipmentCharCatalog::formatCartridgeProcurementStatus($equipment->description);
    }

    /** @return string[] */
    private function getKitHostEquipmentTypes(): array
    {
        return ['ПК', 'Моноблок', 'Системный блок', 'Ноутбук', 'Сервер'];
    }

    /** @return string[] */
    private function getPeripheralEquipmentTypes(): array
    {
        return ['Монитор', 'ИБП', 'Принтер', 'МФУ', 'Сканер'];
    }

    /** @return string[] */
    private function getHostEquipmentLabelPatterns(): array
    {
        return ['систем', 'system', 'моноблок', 'monoblock', 'ноутбук', 'ноут', 'laptop', 'пк', 'computer'];
    }

    /**
     * Условие SQL для выборки хостов (системный блок, ноутбук, моноблок).
     *
     * @param string|null $typeTableAlias алиас equipment_types при справочнике типов
     */
    private function buildHostEquipmentSqlCondition(string $equipmentAlias, ?string $typeTableAlias = null): array
    {
        $or = ['or'];
        foreach ($this->getHostEquipmentLabelPatterns() as $pattern) {
            $or[] = ['ilike', $equipmentAlias . '.name', $pattern];
            $or[] = ['ilike', $equipmentAlias . '.equipment_type', $pattern];
            if ($typeTableAlias !== null) {
                $or[] = ['ilike', $typeTableAlias . '.name', $pattern];
            }
        }

        return $or;
    }

    /**
     * @param int[] $childIds
     */
    private function applyMoveComponentLinkAction(
        array $childIds,
        string $linkAction,
        string $linkType,
        $targetSystemBlockId,
        int &$updated
    ): void {
        if (Yii::$app->db->getTableSchema('equipment_links', false) === null) {
            throw new \DomainException('Таблица связей оборудования недоступна.');
        }

        foreach ($childIds as $childId) {
            $child = Equipment::find()
                ->where(['id' => (int) $childId])
                ->with('equipmentStatus')
                ->one();
            if (!$child || $child->is_deleted || $child->is_archived || $this->isEquipmentFinalStatus($child) || !$this->isLinkableComponentEquipment($child)) {
                continue;
            }

            $resolvedLinkType = $linkType !== ''
                ? $linkType
                : $this->detectLinkTypeForEquipment($child);
            if (!in_array($resolvedLinkType, [EquipmentLink::TYPE_MONITOR, EquipmentLink::TYPE_UPS], true)) {
                continue;
            }

            if ($linkAction === 'detach') {
                $links = EquipmentLink::find()
                    ->where([
                        'child_equipment_id' => (int) $childId,
                        'link_type' => $resolvedLinkType,
                    ])
                    ->all();
                foreach ($links as $link) {
                    $parentId = (int) $link->parent_equipment_id;
                    $link->delete();
                    EquipHistory::log(
                        (int) $childId,
                        'update',
                        ['parent_equipment_id' => $parentId, 'link_type' => $resolvedLinkType],
                        ['parent_equipment_id' => null],
                        'move_component_detach'
                    );
                    $updated++;
                    AuditLog::log('equipment.reassign', 'equipment', (int) $childId, 'success', [
                        'mode' => 'move_component_detach',
                        'parent_id' => $parentId,
                    ]);
                }
                continue;
            }

            if (!$targetSystemBlockId) {
                throw new \DomainException('Укажите целевой системный блок для привязки компонента.');
            }

            $targetId = (int) $targetSystemBlockId;
            if ($targetId === (int) $childId) {
                throw new \DomainException('Нельзя привязать оборудование само к себе.');
            }

            $targetSystemBlock = Equipment::find()
                ->where(['id' => $targetId])
                ->with('equipmentStatus')
                ->one();
            if (!$targetSystemBlock || $targetSystemBlock->is_deleted || $targetSystemBlock->is_archived || $this->isEquipmentFinalStatus($targetSystemBlock) || !$this->isHostEquipment($targetSystemBlock)) {
                throw new \DomainException('Целевой ПК не найден или недоступен для привязки компонента.');
            }
            if ($this->wouldCreateEquipmentLinkCycle($targetId, (int) $childId)) {
                throw new \DomainException('Обнаружена циклическая связь оборудования.');
            }
            if ($resolvedLinkType === EquipmentLink::TYPE_UPS) {
                $hasOtherUps = EquipmentLink::find()
                    ->where(['parent_equipment_id' => $targetId, 'link_type' => EquipmentLink::TYPE_UPS])
                    ->andWhere(['<>', 'child_equipment_id', (int) $childId])
                    ->exists();
                if ($hasOtherUps) {
                    throw new \DomainException('К данному системному блоку уже привязан ИБП.');
                }
            }

            EquipmentLink::deleteAll([
                'child_equipment_id' => (int) $childId,
                'link_type' => $resolvedLinkType,
            ]);

            $equipmentLink = new EquipmentLink();
            $equipmentLink->parent_equipment_id = (int) $targetSystemBlockId;
            $equipmentLink->child_equipment_id = (int) $childId;
            $equipmentLink->link_type = $resolvedLinkType;
            $equipmentLink->created_by = Yii::$app->user->id;
            $equipmentLink->save(false);

            EquipHistory::log(
                (int) $childId,
                'update',
                null,
                ['parent_equipment_id' => (int) $targetSystemBlockId, 'link_type' => $resolvedLinkType],
                'move_component_attach'
            );
            $updated++;

            if ($this->syncComponentToHost($child, $targetSystemBlock)) {
                AuditLog::log('equipment.reassign', 'equipment', $child->id, 'success', [
                    'mode' => 'move_component_sync',
                    'parent_id' => (int) $targetSystemBlockId,
                ]);
            }
        }
    }

    private function detectLinkTypeForEquipment(Equipment $equipment): string
    {
        $typeLower = mb_strtolower(trim((string) $equipment->equipment_type), 'UTF-8');
        if (mb_strpos($typeLower, 'ибп', 0, 'UTF-8') !== false || mb_strpos($typeLower, 'ups', 0, 'UTF-8') !== false) {
            return EquipmentLink::TYPE_UPS;
        }

        return EquipmentLink::TYPE_MONITOR;
    }

    /**
     * Сортировка словаря [id => подпись] по алфавиту для выпадающих списков операций.
     *
     * @param array<int|string, string> $map
     * @return array<int|string, string>
     */
    private function sortLabeledMapAlphabetically(array $map): array
    {
        if ($map === []) {
            return $map;
        }
        if (class_exists(\Collator::class)) {
            $collator = new \Collator('ru_RU');
            uasort($map, static function ($a, $b) use ($collator) {
                return $collator->compare((string) $a, (string) $b);
            });
            return $map;
        }
        uasort($map, static function ($a, $b) {
            return strcmp(
                mb_strtolower((string) $a, 'UTF-8'),
                mb_strtolower((string) $b, 'UTF-8')
            );
        });
        return $map;
    }

    /**
     * Переносит компонент на учёт пользователя и помещения целевого ПК.
     */
    private function syncComponentToHost(Equipment $component, Equipment $host): bool
    {
        $changed = false;
        $oldResponsible = $component->responsible_user_id;
        $hostUserId = $host->responsible_user_id !== null ? (int) $host->responsible_user_id : null;

        if ($component->responsible_user_id !== $hostUserId) {
            $component->responsible_user_id = $hostUserId;
            EquipHistory::log(
                $component->id,
                $hostUserId ? 'assign' : 'unassign',
                ['responsible_user_id' => $oldResponsible],
                ['responsible_user_id' => $hostUserId],
                'move_component_to_host'
            );
            $changed = true;
        }

        if ($host->location_id && (int) $component->location_id !== (int) $host->location_id) {
            $oldLoc = $component->location_id;
            $component->location_id = (int) $host->location_id;
            EquipHistory::log(
                $component->id,
                'move',
                ['location_id' => $oldLoc],
                ['location_id' => $component->location_id],
                'move_component_to_host'
            );
            $changed = true;
        }

        if (!$changed) {
            return false;
        }

        if (!$component->save(false)) {
            return false;
        }

        UserEquipmentCardService::invalidateByUserId((int) $oldResponsible);
        UserEquipmentCardService::ensureCardForUser((int) $oldResponsible);
        UserEquipmentCardService::invalidateByUserId((int) $hostUserId);
        UserEquipmentCardService::ensureCardForUser((int) $hostUserId);

        return true;
    }

    /** @deprecated use isHostEquipment() */
    private function isSystemBlockEquipment(Equipment $equipment): bool
    {
        return $this->isHostEquipment($equipment);
    }

    public function actionLinkComponents()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $parentId = (int) Yii::$app->request->post('parent_equipment_id');
        $childIds = Yii::$app->request->post('child_ids', []);
        $linkType = (string) Yii::$app->request->post('link_type', '');

        if (!in_array($linkType, [EquipmentLink::TYPE_MONITOR, EquipmentLink::TYPE_DISK, EquipmentLink::TYPE_UPS], true)) {
            return ['success' => false, 'message' => 'Неверный тип связи.'];
        }
        $childIds = array_values(array_unique(array_filter(
            array_map('intval', (array) $childIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($parentId <= 0 || $childIds === []) {
            return ['success' => false, 'message' => 'Укажите системный блок и список компонентов.'];
        }
        if ($linkType === EquipmentLink::TYPE_UPS && count($childIds) > 1) {
            return ['success' => false, 'message' => 'К одному системному блоку можно привязать не более одного ИБП.'];
        }
        foreach ($childIds as $childId) {
            if ($childId === $parentId) {
                return ['success' => false, 'message' => 'Нельзя привязать оборудование само к себе.'];
            }
        }

        $lockIds = array_values(array_unique(array_merge([$parentId], $childIds)));
        sort($lockIds, SORT_NUMERIC);

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $placeholders = [];
            $params = [];
            foreach ($lockIds as $idx => $lockId) {
                $pKey = ':id' . $idx;
                $placeholders[] = $pKey;
                $params[$pKey] = $lockId;
            }
            Yii::$app->db->createCommand(
                'SELECT id FROM {{%equipment}} WHERE id IN (' . implode(', ', $placeholders) . ') ORDER BY id ASC FOR UPDATE',
                $params
            )->queryColumn();

            $host = Equipment::find()
                ->where(['id' => $parentId])
                ->with('equipmentStatus')
                ->one();
            if (!$host || $host->is_deleted || $host->is_archived || $this->isEquipmentFinalStatus($host) || !$this->isHostEquipment($host)) {
                $transaction->rollBack();
                return ['success' => false, 'message' => 'Целевой ПК не найден или недоступен для привязки.'];
            }

            if ($linkType === EquipmentLink::TYPE_UPS) {
                $hasExistingUps = EquipmentLink::find()
                    ->where(['parent_equipment_id' => $parentId, 'link_type' => EquipmentLink::TYPE_UPS])
                    ->andWhere(['not in', 'child_equipment_id', $childIds])
                    ->exists();
                if ($hasExistingUps) {
                    $transaction->rollBack();
                    return ['success' => false, 'message' => 'К данному системному блоку уже привязан ИБП.'];
                }
            }

            /** @var Equipment[] $children */
            $children = [];
            foreach ($childIds as $childId) {
                $child = Equipment::find()
                    ->where(['id' => $childId])
                    ->with('equipmentStatus')
                    ->one();
                if (!$child || $child->is_deleted || $child->is_archived) {
                    $transaction->rollBack();
                    return ['success' => false, 'message' => 'Компонент #' . $childId . ' не найден или недоступен для привязки.'];
                }
                if ($this->isEquipmentFinalStatus($child)) {
                    $transaction->rollBack();
                    return ['success' => false, 'message' => 'Нельзя привязать списанное оборудование (#' . $childId . ').'];
                }
                if (!$this->isCompatibleLinkChild($child, $linkType)) {
                    $transaction->rollBack();
                    return ['success' => false, 'message' => 'Несовместимый тип оборудования для выбранной связи (#' . $childId . ').'];
                }
                if ($this->wouldCreateEquipmentLinkCycle($parentId, $childId)) {
                    $transaction->rollBack();
                    return ['success' => false, 'message' => 'Обнаружена циклическая связь оборудования.'];
                }
                $children[$childId] = $child;
            }

            foreach ($childIds as $childId) {
                EquipmentLink::deleteAll(['child_equipment_id' => $childId, 'link_type' => $linkType]);
                $link = new EquipmentLink();
                $link->parent_equipment_id = $parentId;
                $link->child_equipment_id = $childId;
                $link->link_type = $linkType;
                $link->created_by = Yii::$app->user->id;
                $link->save(false);

                $this->syncComponentToHost($children[$childId], $host);
            }
            $transaction->commit();
            return ['success' => true, 'message' => 'Компоненты успешно привязаны к ПК.'];
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('ArmController::actionLinkComponents failed: ' . $e->getMessage(), __METHOD__);
            return ['success' => false, 'message' => 'Ошибка привязки компонентов.'];
        }
    }

    public function actionExportXlsx()
    {
        $params = Yii::$app->request->queryParams;
        $idsRaw = trim((string)($params['ids'] ?? ''));
        $ids = [];
        if ($idsRaw !== '') {
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $idsRaw)))));
        }

        if (!empty($ids)) {
            $models = Equipment::find()
                ->with(['responsibleUser', 'location', 'equipmentStatus'])
                ->where(['id' => $ids, 'is_deleted' => false])
                ->orderBy(['id' => SORT_ASC])
                ->all();
        } else {
            $searchModel = new ArmSearch();
            $params['ArmSearch'] = $params['ArmSearch'] ?? [];
            $scopeFromRequest = trim((string) ($params['location_scope'] ?? $params['ArmSearch']['location_scope'] ?? ''));
            $params['ArmSearch']['location_scope'] = $scopeFromRequest !== ''
                ? $scopeFromRequest
                : ($this->id === 'warehouse' ? 'warehouse_only' : 'exclude_warehouse');
            if (!empty($params['equipment_type'])) {
                $params['ArmSearch']['equipment_type'] = (string) $params['equipment_type'];
            }
            $filterModelRaw = isset($params['filterModel']) ? trim((string) $params['filterModel']) : '';
            $sortModelRaw = isset($params['sortModel']) ? trim((string) $params['sortModel']) : '';
            if ($filterModelRaw !== '' || $sortModelRaw !== '') {
                $params['ArmSearch'] = $params['ArmSearch'] ?? [];
                if ($filterModelRaw !== '') {
                    $params['ArmSearch']['ag_filter_model'] = $filterModelRaw;
                }
                if ($sortModelRaw !== '') {
                    $params['ArmSearch']['ag_sort_model'] = $sortModelRaw;
                }
            }
            $quickSearch = isset($params['quickSearch']) ? trim((string) $params['quickSearch']) : '';
            if ($quickSearch !== '') {
                $params['ArmSearch'] = $params['ArmSearch'] ?? [];
                $params['ArmSearch']['quick_search'] = $quickSearch;
            }
            $provider = $searchModel->search($params);
            $provider->pagination = false;
            $models = $provider->getModels();
        }

        $showTypeWithNameInGrid = empty($ids)
            && (!isset($searchModel) || trim((string) $searchModel->equipment_type) === '');

        $exportModelIds = array_map(static fn($m) => (int) $m->id, $models);
        $charsByEquipment = $this->loadPartCharValuesByEquipment($exportModelIds);
        $linksByParent = $this->loadLinkedComponents($exportModelIds);
        $hasPrinterPasswordByEquipment = $this->equipmentSecretService->hasSecretsBatch(
            $exportModelIds,
            EquipmentSecretService::KEY_PRINTER_PASSWORD
        );
        $isWarehouseExport = $this->id === 'warehouse'
            || (($params['ArmSearch']['location_scope'] ?? '') === 'warehouse_only');
        $previousUsersByEquipment = $isWarehouseExport
            ? EquipHistory::loadPreviousResponsibleNames($exportModelIds)
            : [];

        $columnMap = [
            'user_name' => ['Пользователь', static fn($m, $chars, $links) => $m->responsibleUser ? $m->responsibleUser->getDisplayName() : ''],
            'previous_user_name' => [
                'Предыдущий пользователь',
                static fn($m, $chars, $links) => (string) ($previousUsersByEquipment[(int) $m->id] ?? ''),
            ],
            'location_name' => ['Помещение', static fn($m, $chars, $links) => $m->location ? $m->location->name : ''],
            'status_name' => ['Статус', static fn($m, $chars, $links) => $m->equipmentStatus ? $m->equipmentStatus->status_name : ''],
            'cpu' => ['ЦП', static fn($m, $chars, $links) => $chars['cpu'] ?? ''],
            'ram' => ['ОЗУ', static fn($m, $chars, $links) => $chars['ram'] ?? ''],
            'disk' => ['Диск', static fn($m, $chars, $links) => implode(
                "\n",
                EquipmentCharCatalog::formatDiskGridLines(
                    (string) ($chars['disk'] ?? ''),
                    $links['disk'] ?? []
                )
            )],
            'system_block' => [
                'Тип/Название техники',
                fn($m, $chars, $links) => $showTypeWithNameInGrid
                    ? $this->formatEquipmentTypeAndNameForGrid($m)
                    : (string) ($m->name ?? ''),
            ],
            'inventory_number' => ['Инв. №', static fn($m, $chars, $links) => $m->inventory_number ?? ''],
            'purchase_date' => ['Дата закупки', fn($m, $chars, $links) => $this->formatPurchaseDateForGrid($m)],
            'monitor' => ['Монитор', static fn($m, $chars, $links) => EquipmentCharCatalog::formatMonitorColumnValue(
                !empty($links['monitor']) ? (string) ($chars['monitor'] ?? '') : '',
                $links['monitor'] ?? []
            )],
            'ups' => ['ИБП', static fn($m, $chars, $links) => EquipmentCharCatalog::formatMonitorColumnValue(
                '',
                $links['ups'] ?? []
            )],
            'hostname' => ['Имя ПК', static fn($m, $chars, $links) => $chars['hostname'] ?? ''],
            'ip' => ['IP адрес', fn($m, $chars, $links) => $this->formatIpForGrid($m, $chars)],
            'os' => ['ОС', static fn($m, $chars, $links) => $chars['os'] ?? ''],
            'screen_diagonal' => ['Диагональ экрана', static fn($m, $chars, $links) => $chars['screen_diagonal'] ?? ''],
            'cartridge_procurement' => ['Закупка картриджей', fn($m, $chars, $links) => $this->formatCartridgeProcurementForGrid($m)],
            'other_tech' => ['Комментарий', fn($m, $chars, $links) => $this->formatOtherTechForGrid($m, $chars)],
        ];

        $catalog = EquipmentCharCatalog::getArmGridColumnCatalog();
        foreach (EquipmentCharCatalog::getArmGridExtraPartCharFields() as $field) {
            if (isset($columnMap[$field])) {
                continue;
            }
            $header = $catalog['labels'][$field] ?? $field;
            if ($field === EquipmentSecretService::KEY_PRINTER_PASSWORD) {
                $columnMap[$field] = [
                    $header,
                    static fn($m, $chars, $links) => !empty($hasPrinterPasswordByEquipment[(int) $m->id])
                        ? EquipmentSecretService::MASK_PLACEHOLDER
                        : '',
                ];
                continue;
            }
            $columnMap[$field] = [$header, static fn($m, $chars, $links) => $chars[$field] ?? ''];
        }

        $defaultCols = ['user_name', 'location_name', 'status_name', 'cpu', 'ram', 'disk', 'system_block', 'inventory_number', 'purchase_date', 'monitor', 'ups', 'hostname', 'ip', 'os', 'other_tech'];
        if ($this->id === 'warehouse') {
            $defaultCols = array_values(array_filter(
                $defaultCols,
                static fn(string $colId): bool => !in_array($colId, ['user_name', 'hostname', 'ip'], true)
            ));
            array_unshift($defaultCols, 'previous_user_name');
        }
        $scope = trim((string)($params['export_scope'] ?? 'all'));
        $colsParam = trim((string)($params['cols'] ?? ''));
        $selectedCols = $defaultCols;
        if ($scope === 'visible' && $colsParam !== '') {
            $requested = array_values(array_unique(array_filter(array_map('trim', explode(',', $colsParam)))));
            $filtered = array_values(array_filter($requested, static fn($c) => isset($columnMap[$c])));
            if ($this->id === 'warehouse') {
                $filtered = array_values(array_filter($filtered, static fn($c) => $c !== 'user_name'));
            }
            if (!empty($filtered)) {
                $selectedCols = $filtered;
            }
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($selectedCols as $idx => $colId) {
            $sheet->setCellValueExplicit(
                [$idx + 1, 1],
                $this->neutralizeSpreadsheetValue($columnMap[$colId][0]),
                DataType::TYPE_STRING
            );
        }

        $row = 2;
        foreach ($models as $model) {
            $chars = $charsByEquipment[$model->id] ?? [];
            $links = $linksByParent[(int)$model->id] ?? ['monitor' => [], 'disk' => [], 'ups' => []];
            foreach ($selectedCols as $idx => $colId) {
                $valueFactory = $columnMap[$colId][1];
                $sheet->setCellValueExplicit(
                    [$idx + 1, $row],
                    $this->neutralizeSpreadsheetValue($valueFactory($model, $chars, $links)),
                    DataType::TYPE_STRING
                );
            }
            $row++;
        }

        $tmpBase = tempnam(sys_get_temp_dir(), 'ias_xlsx_');
        if ($tmpBase === false) {
            throw new \RuntimeException('Не удалось создать временный файл экспорта.');
        }
        $file = $tmpBase . '.xlsx';
        @unlink($tmpBase);
        (new Xlsx($spreadsheet))->save($file);

        $response = Yii::$app->response;
        $response->on(Response::EVENT_AFTER_SEND, static function () use ($file): void {
            if (is_file($file)) {
                @unlink($file);
            }
        });

        return $response->sendFile($file, 'equipment_export.xlsx');
    }

    /**
     * Сводный отчёт по парку активных ТС (XLSX — 4 листа, HTML для печати, PDF A4 landscape).
     */
    public function actionExportFleetSummary($format = 'xlsx')
    {
        $format = strtolower(trim((string) $format));
        if (!in_array($format, ['xlsx', 'html', 'pdf'], true)) {
            $format = 'xlsx';
        }

        $report = $this->buildFleetSummaryData();
        $generatedAt = date('d.m.Y H:i');
        $generatedBy = Yii::$app->user->identity ? Yii::$app->user->identity->getDisplayName() : '';
        $dateStamp = date('Ymd');

        AuditLog::log('equipment.export_fleet_summary', 'equipment', null, 'success', [
            'format' => $format,
            'total_active' => (int) ($report['kpis']['total'] ?? 0),
        ]);

        if ($format === 'xlsx') {
            $spreadsheet = $this->buildFleetSummarySpreadsheet($report, $generatedAt, $generatedBy);

            $tmpBase = tempnam(sys_get_temp_dir(), 'ias_fleet_xlsx_');
            if ($tmpBase === false) {
                throw new \RuntimeException('Не удалось создать временный файл сводного отчёта.');
            }
            $file = $tmpBase . '.xlsx';
            @unlink($tmpBase);
            (new Xlsx($spreadsheet))->save($file);

            $response = Yii::$app->response;
            $response->on(Response::EVENT_AFTER_SEND, static function () use ($file): void {
                if (is_file($file)) {
                    @unlink($file);
                }
            });

            return $response->sendFile($file, 'fleet_summary_' . $dateStamp . '.xlsx');
        }

        $html = $this->renderPartial('fleet-report', [
            'report' => $report,
            'format' => $format,
            'generatedAt' => $generatedAt,
            'generatedBy' => $generatedBy,
        ]);

        if ($format === 'pdf') {
            $pdfBinary = $this->renderHtmlToPdf($html, 'A4', 'landscape');

            return Yii::$app->response->sendContentAsFile($pdfBinary, 'fleet_summary_' . $dateStamp . '.pdf', [
                'mimeType' => 'application/pdf',
                'inline' => false,
            ]);
        }

        Yii::$app->response->format = Response::FORMAT_RAW;
        Yii::$app->response->headers->set('Content-Type', 'text/html; charset=UTF-8');

        return $html;
    }

    /**
     * Агрегация данных для сводного отчёта по активному парку ТС (без N+1).
     *
     * @return array<string, mixed>
     */
    private function buildFleetSummaryData(): array
    {
        $db = Yii::$app->db;
        $schema = Equipment::getTableSchema();
        $usesTypeDict = EquipmentTypes::usesDictionary();
        $hasAccountingCategory = $schema !== null && isset($schema->columns['accounting_category']);
        $hasAssetCode = $schema !== null && isset($schema->columns['asset_code']);

        $todayDt = new \DateTimeImmutable('today');
        $today = $todayDt->format('Y-m-d');
        $expiringLimit = $todayDt->modify('+60 days')->format('Y-m-d');

        $activeWhere = [
            'and',
            ['or', ['e.is_deleted' => false], ['e.is_deleted' => null]],
            ['or', ['e.is_archived' => false], ['e.is_archived' => null]],
        ];

        $typeExpr = $usesTypeDict
            ? "COALESCE(NULLIF(TRIM(et.name), ''), 'Не указан')"
            : "COALESCE(NULLIF(TRIM(e.equipment_type), ''), 'Не указан')";

        $categoryCases = [];
        if ($hasAccountingCategory) {
            $categoryCases[] = "WHEN LOWER(COALESCE(e.accounting_category, '')) = 'mc04' THEN 'mc04'";
            $categoryCases[] = "WHEN LOWER(COALESCE(e.accounting_category, '')) = 'os' THEN 'os'";
        }
        if ($hasAssetCode) {
            $categoryCases[] = "WHEN UPPER(COALESCE(e.asset_code, '')) LIKE 'MC04%' THEN 'mc04'";
        }
        $categoryCases[] = "WHEN UPPER(COALESCE(e.inventory_number, '')) LIKE 'МЦ%' OR UPPER(COALESCE(e.inventory_number, '')) LIKE 'MC%' THEN 'mc04'";
        $categoryExpr = 'CASE ' . implode(' ', $categoryCases) . " ELSE 'os' END";

        $nonStockWithoutResponsibleSql = "e.responsible_user_id IS NULL"
            . " AND COALESCE(s.status_code, '') NOT IN ('in_stock', 'writeoff')"
            . " AND COALESCE(l.location_type, '') <> 'склад'";

        // Справочник статусов
        $statusDefs = (new \yii\db\Query())
            ->select(['id', 'status_code', 'status_name'])
            ->from(DicEquipmentStatus::tableName())
            ->where(['not', ['status_code' => 'archived']])
            ->orderBy(['sort_order' => SORT_ASC, 'id' => SORT_ASC])
            ->all($db);

        $statusColumns = [];
        foreach ($statusDefs as $st) {
            $code = trim((string) ($st['status_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $statusColumns[$code] = (string) ($st['status_name'] ?? $code);
        }
        foreach ([
            'in_use' => 'В эксплуатации',
            'in_stock' => 'На складе',
            'in_repair' => 'В ремонте',
            'faulty' => 'Неисправно',
            'writeoff' => 'Списано',
        ] as $fallbackCode => $fallbackName) {
            if (!isset($statusColumns[$fallbackCode])) {
                $statusColumns[$fallbackCode] = $fallbackName;
            }
        }

        // 1. KPI-сводка (1 SQL-запрос)
        $kpiRow = (new \yii\db\Query())
            ->select([
                'total' => new \yii\db\Expression('COUNT(*)'),
                'in_use' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'in_use' THEN 1 ELSE 0 END)"),
                'in_stock' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'in_stock' THEN 1 ELSE 0 END)"),
                'in_repair' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'in_repair' THEN 1 ELSE 0 END)"),
                'faulty' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'faulty' THEN 1 ELSE 0 END)"),
                'writeoff' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'writeoff' THEN 1 ELSE 0 END)"),
                'os_count' => new \yii\db\Expression("SUM(CASE WHEN ({$categoryExpr}) = 'os' THEN 1 ELSE 0 END)"),
                'mc04_count' => new \yii\db\Expression("SUM(CASE WHEN ({$categoryExpr}) = 'mc04' THEN 1 ELSE 0 END)"),
                'without_responsible' => new \yii\db\Expression("SUM(CASE WHEN {$nonStockWithoutResponsibleSql} THEN 1 ELSE 0 END)"),
                'expiring_warranty' => new \yii\db\Expression('SUM(CASE WHEN e.warranty_until IS NOT NULL AND e.warranty_until >= :today AND e.warranty_until <= :expiringLimit THEN 1 ELSE 0 END)'),
                'expired_warranty' => new \yii\db\Expression('SUM(CASE WHEN e.warranty_until IS NOT NULL AND e.warranty_until < :today THEN 1 ELSE 0 END)'),
            ])
            ->from(['e' => Equipment::tableName()])
            ->leftJoin(['s' => DicEquipmentStatus::tableName()], 's.id = e.status_id')
            ->leftJoin(['l' => Location::tableName()], 'l.id = e.location_id')
            ->where($activeWhere)
            ->addParams([':today' => $today, ':expiringLimit' => $expiringLimit])
            ->one($db) ?: [];

        $totalActive = (int) ($kpiRow['total'] ?? 0);
        $kpis = [
            'total' => $totalActive,
            'in_use' => (int) ($kpiRow['in_use'] ?? 0),
            'in_stock' => (int) ($kpiRow['in_stock'] ?? 0),
            'in_repair' => (int) ($kpiRow['in_repair'] ?? 0),
            'faulty' => (int) ($kpiRow['faulty'] ?? 0),
            'writeoff' => (int) ($kpiRow['writeoff'] ?? 0),
            'os_count' => (int) ($kpiRow['os_count'] ?? 0),
            'mc04_count' => (int) ($kpiRow['mc04_count'] ?? 0),
            'without_responsible' => (int) ($kpiRow['without_responsible'] ?? 0),
            'expiring_warranty' => (int) ($kpiRow['expiring_warranty'] ?? 0),
            'expired_warranty' => (int) ($kpiRow['expired_warranty'] ?? 0),
        ];

        // 2. Разбивка по типам и статусам (1 SQL-запрос)
        $typeQuery = (new \yii\db\Query())
            ->select([
                'type_name' => new \yii\db\Expression($typeExpr),
                'status_code' => new \yii\db\Expression("COALESCE(NULLIF(TRIM(s.status_code), ''), '_other')"),
                'status_name' => new \yii\db\Expression("COALESCE(NULLIF(TRIM(s.status_name), ''), 'Не указан')"),
                'cnt' => new \yii\db\Expression('COUNT(*)'),
            ])
            ->from(['e' => Equipment::tableName()])
            ->leftJoin(['s' => DicEquipmentStatus::tableName()], 's.id = e.status_id')
            ->where($activeWhere)
            ->groupBy([
                new \yii\db\Expression($typeExpr),
                new \yii\db\Expression("COALESCE(NULLIF(TRIM(s.status_code), ''), '_other')"),
                new \yii\db\Expression("COALESCE(NULLIF(TRIM(s.status_name), ''), 'Не указан')"),
            ]);
        if ($usesTypeDict) {
            $typeQuery->leftJoin(['et' => 'equipment_types'], 'et.id = e.equipment_type_id');
        }
        $typeRawRows = $typeQuery->all($db);

        $byTypeMap = [];
        foreach ($typeRawRows as $row) {
            $typeName = (string) ($row['type_name'] ?? 'Не указан');
            $stCode = (string) ($row['status_code'] ?? '_other');
            $stName = (string) ($row['status_name'] ?? 'Не указан');
            $cnt = (int) ($row['cnt'] ?? 0);

            if (!isset($statusColumns[$stCode])) {
                $statusColumns[$stCode] = $stName;
            }
            if (!isset($byTypeMap[$typeName])) {
                $byTypeMap[$typeName] = [
                    'type_name' => $typeName,
                    'statuses' => [],
                    'total' => 0,
                    'pct' => 0.0,
                ];
            }
            $byTypeMap[$typeName]['statuses'][$stCode] = ($byTypeMap[$typeName]['statuses'][$stCode] ?? 0) + $cnt;
            $byTypeMap[$typeName]['total'] += $cnt;
        }

        $statusTotals = array_fill_keys(array_keys($statusColumns), 0);
        foreach ($byTypeMap as &$tRow) {
            foreach (array_keys($statusColumns) as $stCode) {
                $val = (int) ($tRow['statuses'][$stCode] ?? 0);
                $tRow['statuses'][$stCode] = $val;
                $statusTotals[$stCode] += $val;
            }
            $tRow['pct'] = $totalActive > 0 ? round(($tRow['total'] / $totalActive) * 100, 1) : 0.0;
        }
        unset($tRow);

        $byType = array_values($byTypeMap);
        usort($byType, static function (array $a, array $b): int {
            if ($b['total'] !== $a['total']) {
                return $b['total'] <=> $a['total'];
            }

            return strcmp($a['type_name'], $b['type_name']);
        });

        // 3. Разбивка по помещениям / кабинетам (1 SQL-запрос)
        $locationRawRows = (new \yii\db\Query())
            ->select([
                'location_name' => new \yii\db\Expression("COALESCE(NULLIF(TRIM(l.name), ''), 'Помещение не указано')"),
                'location_type' => new \yii\db\Expression("COALESCE(NULLIF(TRIM(l.location_type), ''), '—')"),
                'total' => new \yii\db\Expression('COUNT(*)'),
                'in_use' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'in_use' THEN 1 ELSE 0 END)"),
                'in_stock' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'in_stock' THEN 1 ELSE 0 END)"),
                'faulty_repair' => new \yii\db\Expression("SUM(CASE WHEN s.status_code IN ('faulty', 'in_repair') THEN 1 ELSE 0 END)"),
                'writeoff' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'writeoff' THEN 1 ELSE 0 END)"),
            ])
            ->from(['e' => Equipment::tableName()])
            ->leftJoin(['l' => Location::tableName()], 'l.id = e.location_id')
            ->leftJoin(['s' => DicEquipmentStatus::tableName()], 's.id = e.status_id')
            ->where($activeWhere)
            ->groupBy([
                'l.id',
                new \yii\db\Expression("COALESCE(NULLIF(TRIM(l.name), ''), 'Помещение не указано')"),
                new \yii\db\Expression("COALESCE(NULLIF(TRIM(l.location_type), ''), '—')"),
            ])
            ->orderBy(['total' => SORT_DESC, 'location_name' => SORT_ASC])
            ->all($db);

        $byLocation = [];
        foreach ($locationRawRows as $lRow) {
            $locTotal = (int) ($lRow['total'] ?? 0);
            $byLocation[] = [
                'location_name' => (string) ($lRow['location_name'] ?? 'Помещение не указано'),
                'location_type' => (string) ($lRow['location_type'] ?? '—'),
                'total' => $locTotal,
                'in_use' => (int) ($lRow['in_use'] ?? 0),
                'in_stock' => (int) ($lRow['in_stock'] ?? 0),
                'faulty_repair' => (int) ($lRow['faulty_repair'] ?? 0),
                'writeoff' => (int) ($lRow['writeoff'] ?? 0),
                'pct' => $totalActive > 0 ? round(($locTotal / $totalActive) * 100, 1) : 0.0,
            ];
        }

        // 4. Риски и контроль: гарантия (просрочена / истекает <=60 дн.) или нет МОЛ (вне склада) — лимит 2000 строк
        $riskSelect = [
            'id' => 'e.id',
            'inventory_number' => 'e.inventory_number',
            'name' => 'e.name',
            'type_name' => new \yii\db\Expression($typeExpr),
            'status_code' => 's.status_code',
            'status_name' => 's.status_name',
            'location_name' => 'l.name',
            'location_type' => 'l.location_type',
            'responsible_user_id' => 'e.responsible_user_id',
            'responsible_name' => 'u.full_name',
            'warranty_until' => 'e.warranty_until',
            'category_code' => new \yii\db\Expression($categoryExpr),
        ];
        if ($hasAssetCode) {
            $riskSelect['asset_code'] = 'e.asset_code';
        }

        $riskWhere = new \yii\db\Expression(
            '((e.warranty_until IS NOT NULL AND e.warranty_until <= :expiringLimit) OR (' . $nonStockWithoutResponsibleSql . '))'
        );

        $riskQuery = (new \yii\db\Query())
            ->select($riskSelect)
            ->from(['e' => Equipment::tableName()])
            ->leftJoin(['s' => DicEquipmentStatus::tableName()], 's.id = e.status_id')
            ->leftJoin(['l' => Location::tableName()], 'l.id = e.location_id')
            ->leftJoin(['u' => Users::tableName()], 'u.id = e.responsible_user_id')
            ->where($activeWhere)
            ->andWhere($riskWhere)
            ->addParams([':expiringLimit' => $expiringLimit])
            ->orderBy([
                new \yii\db\Expression('CASE WHEN e.warranty_until IS NOT NULL AND e.warranty_until < :today THEN 0 WHEN e.warranty_until IS NOT NULL AND e.warranty_until <= :expiringLimit THEN 1 ELSE 2 END ASC'),
                new \yii\db\Expression('e.warranty_until ASC NULLS LAST'),
                'e.id' => SORT_ASC,
            ])
            ->addParams([':today' => $today, ':expiringLimit' => $expiringLimit])
            ->limit(2001);
        if ($usesTypeDict) {
            $riskQuery->leftJoin(['et' => 'equipment_types'], 'et.id = e.equipment_type_id');
        }
        $riskRawRows = $riskQuery->all($db);
        $risksTruncated = count($riskRawRows) > 2000;
        if ($risksTruncated) {
            $riskRawRows = array_slice($riskRawRows, 0, 2000);
        }

        $riskItems = [];
        foreach ($riskRawRows as $rRow) {
            $warrantyRaw = trim((string) ($rRow['warranty_until'] ?? ''));
            $warrantyDisplay = '—';
            $isExpired = false;
            $isExpiring = false;
            $daysDelta = null;

            if ($warrantyRaw !== '') {
                try {
                    $wDt = new \DateTimeImmutable($warrantyRaw);
                    $warrantyDisplay = $wDt->format('d.m.Y');
                    $diff = $todayDt->diff($wDt);
                    $daysDelta = $diff->invert ? -((int) $diff->days) : (int) $diff->days;
                    if ($daysDelta < 0) {
                        $isExpired = true;
                    } elseif ($daysDelta <= 60) {
                        $isExpiring = true;
                    }
                } catch (\Throwable $e) {
                    $warrantyDisplay = $warrantyRaw;
                }
            }

            $statusCode = (string) ($rRow['status_code'] ?? '');
            $locType = (string) ($rRow['location_type'] ?? '');
            $missingResponsible = ($rRow['responsible_user_id'] === null)
                && !in_array($statusCode, ['in_stock', 'writeoff'], true)
                && $locType !== 'склад';

            $reasons = [];
            $severity = 'info';
            if ($isExpired) {
                $reasons[] = 'Гарантия истекла (' . abs((int) $daysDelta) . ' дн. назад)';
                $severity = 'expired';
            } elseif ($isExpiring) {
                $reasons[] = 'Гарантия истекает (осталось ' . (int) $daysDelta . ' дн.)';
                $severity = 'expiring';
            }
            if ($missingResponsible) {
                $reasons[] = 'Не назначен МОЛ';
                if ($severity === 'info') {
                    $severity = 'no_mol';
                }
            }

            $catCode = (string) ($rRow['category_code'] ?? Equipment::ACCOUNTING_CATEGORY_OS);
            $riskItems[] = [
                'id' => (int) ($rRow['id'] ?? 0),
                'asset_code' => trim((string) ($rRow['asset_code'] ?? '')),
                'inventory_number' => trim((string) ($rRow['inventory_number'] ?? '')),
                'name' => trim((string) ($rRow['name'] ?? '')),
                'type_name' => (string) ($rRow['type_name'] ?? 'Не указан'),
                'status_name' => trim((string) ($rRow['status_name'] ?? '')) ?: '—',
                'location_name' => trim((string) ($rRow['location_name'] ?? '')) ?: '—',
                'responsible_name' => trim((string) ($rRow['responsible_name'] ?? '')) ?: 'Не назначен',
                'warranty_until' => $warrantyDisplay,
                'category_label' => $catCode === Equipment::ACCOUNTING_CATEGORY_MC04 ? 'МЦ.04' : 'ОС',
                'reason' => implode('; ', $reasons),
                'severity' => $severity,
            ];
        }

        // 5. Учётные категории (ОС vs МЦ.04) — сводка и разбивка по типам (2 лёгких агрегатных запроса)
        $catRawRows = (new \yii\db\Query())
            ->select([
                'category_code' => new \yii\db\Expression($categoryExpr),
                'total' => new \yii\db\Expression('COUNT(*)'),
                'in_use' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'in_use' THEN 1 ELSE 0 END)"),
                'in_stock' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'in_stock' THEN 1 ELSE 0 END)"),
                'in_repair' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'in_repair' THEN 1 ELSE 0 END)"),
                'faulty' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'faulty' THEN 1 ELSE 0 END)"),
                'writeoff' => new \yii\db\Expression("SUM(CASE WHEN s.status_code = 'writeoff' THEN 1 ELSE 0 END)"),
            ])
            ->from(['e' => Equipment::tableName()])
            ->leftJoin(['s' => DicEquipmentStatus::tableName()], 's.id = e.status_id')
            ->where($activeWhere)
            ->groupBy([new \yii\db\Expression($categoryExpr)])
            ->all($db);

        $catMeta = [
            Equipment::ACCOUNTING_CATEGORY_OS => [
                'code' => Equipment::ACCOUNTING_CATEGORY_OS,
                'label' => 'ОС (Основные средства)',
                'short_label' => 'ОС',
                'prefix' => 'UTS-',
            ],
            Equipment::ACCOUNTING_CATEGORY_MC04 => [
                'code' => Equipment::ACCOUNTING_CATEGORY_MC04,
                'label' => 'МЦ.04 (Забалансовый учёт)',
                'short_label' => 'МЦ.04',
                'prefix' => 'MC04-',
            ],
        ];
        $byCategoryMap = [];
        foreach ($catMeta as $code => $meta) {
            $byCategoryMap[$code] = array_merge($meta, [
                'total' => 0,
                'pct' => 0.0,
                'in_use' => 0,
                'in_stock' => 0,
                'in_repair' => 0,
                'faulty' => 0,
                'writeoff' => 0,
            ]);
        }
        foreach ($catRawRows as $cRow) {
            $code = (string) ($cRow['category_code'] ?? Equipment::ACCOUNTING_CATEGORY_OS);
            if (!isset($byCategoryMap[$code])) {
                continue;
            }
            $cnt = (int) ($cRow['total'] ?? 0);
            $byCategoryMap[$code]['total'] = $cnt;
            $byCategoryMap[$code]['pct'] = $totalActive > 0 ? round(($cnt / $totalActive) * 100, 1) : 0.0;
            $byCategoryMap[$code]['in_use'] = (int) ($cRow['in_use'] ?? 0);
            $byCategoryMap[$code]['in_stock'] = (int) ($cRow['in_stock'] ?? 0);
            $byCategoryMap[$code]['in_repair'] = (int) ($cRow['in_repair'] ?? 0);
            $byCategoryMap[$code]['faulty'] = (int) ($cRow['faulty'] ?? 0);
            $byCategoryMap[$code]['writeoff'] = (int) ($cRow['writeoff'] ?? 0);
        }

        $catByTypeQuery = (new \yii\db\Query())
            ->select([
                'type_name' => new \yii\db\Expression($typeExpr),
                'os_count' => new \yii\db\Expression("SUM(CASE WHEN ({$categoryExpr}) = 'os' THEN 1 ELSE 0 END)"),
                'mc04_count' => new \yii\db\Expression("SUM(CASE WHEN ({$categoryExpr}) = 'mc04' THEN 1 ELSE 0 END)"),
                'total' => new \yii\db\Expression('COUNT(*)'),
            ])
            ->from(['e' => Equipment::tableName()])
            ->where($activeWhere)
            ->groupBy([new \yii\db\Expression($typeExpr)])
            ->orderBy(['total' => SORT_DESC, 'type_name' => SORT_ASC]);
        if ($usesTypeDict) {
            $catByTypeQuery->leftJoin(['et' => 'equipment_types'], 'et.id = e.equipment_type_id');
        }
        $categoryByType = [];
        foreach ($catByTypeQuery->all($db) as $ctRow) {
            $tTotal = (int) ($ctRow['total'] ?? 0);
            $osCnt = (int) ($ctRow['os_count'] ?? 0);
            $mcCnt = (int) ($ctRow['mc04_count'] ?? 0);
            $categoryByType[] = [
                'type_name' => (string) ($ctRow['type_name'] ?? 'Не указан'),
                'os_count' => $osCnt,
                'mc04_count' => $mcCnt,
                'total' => $tTotal,
                'mc04_pct' => $tTotal > 0 ? round(($mcCnt / $tTotal) * 100, 1) : 0.0,
            ];
        }

        return [
            'kpis' => $kpis,
            'statusColumns' => $statusColumns,
            'statusTotals' => $statusTotals,
            'byType' => $byType,
            'byLocation' => $byLocation,
            'riskItems' => $riskItems,
            'risksTruncated' => $risksTruncated,
            'byCategory' => array_values($byCategoryMap),
            'categoryByType' => $categoryByType,
            'asOfDate' => $todayDt->format('d.m.Y'),
        ];
    }

    /**
     * Формирует 4-листовой стилизованный Excel-отчёт по парку ТС.
     *
     * @param array<string, mixed> $report
     */
    private function buildFleetSummarySpreadsheet(array $report, string $generatedAt, string $generatedBy): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('ИАС УТС ФГУП «ВНИИ «Центр»')
            ->setTitle('Сводный отчёт по парку технических средств');

        $kpis = $report['kpis'];
        $statusColumns = $report['statusColumns'];
        $statusTotals = $report['statusTotals'];

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A5F']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
        ];
        $cellBorderStyle = [
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ];
        $totalRowStyle = [
            'font' => ['bold' => true, 'size' => 10],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']],
                'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '475569']],
            ],
        ];

        // ===== Лист 1: Сводка по типам =====
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Сводка по типам');

        $this->writeSpreadsheetString($sheet1, 1, 1, 'Сводный отчёт по парку технических средств — ФГУП «ВНИИ «Центр»');
        $sheet1->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $this->writeSpreadsheetString(
            $sheet1,
            1,
            2,
            'Сформировано: ' . $generatedAt . ($generatedBy !== '' ? ' | ' . $generatedBy : '')
        );
        $sheet1->getStyle('A2')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('475569');

        $kpiPairs = [
            ['Всего активных ТС', $kpis['total'], 'ОС (основные средства)', $kpis['os_count']],
            ['В эксплуатации', $kpis['in_use'], 'МЦ.04 (забалансовый учёт)', $kpis['mc04_count']],
            ['На складе', $kpis['in_stock'], 'Без МОЛ (вне склада)', $kpis['without_responsible']],
            ['В ремонте / Неисправно', $kpis['in_repair'] + $kpis['faulty'], 'Гарантия истекает (≤60 дн.)', $kpis['expiring_warranty']],
            ['Списано (активных записей)', $kpis['writeoff'], 'Гарантия истекла', $kpis['expired_warranty']],
        ];
        $r = 4;
        foreach ($kpiPairs as $pair) {
            $this->writeSpreadsheetString($sheet1, 1, $r, $pair[0]);
            $sheet1->setCellValueExplicit([2, $r], (int) $pair[1], DataType::TYPE_NUMERIC);
            $this->writeSpreadsheetString($sheet1, 3, $r, $pair[2]);
            $sheet1->setCellValueExplicit([4, $r], (int) $pair[3], DataType::TYPE_NUMERIC);
            $sheet1->getStyle('A' . $r . ':D' . $r)->applyFromArray($cellBorderStyle);
            $sheet1->getStyle('A' . $r)->getFont()->setBold(true);
            $sheet1->getStyle('C' . $r)->getFont()->setBold(true);
            $sheet1->getStyle('A' . $r)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');
            $sheet1->getStyle('C' . $r)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');
            $r++;
        }

        $headerRow1 = 10;
        $headers1 = array_merge(['Тип ТС'], array_values($statusColumns), ['Итого', 'Доля, %']);
        $colCount1 = count($headers1);
        foreach ($headers1 as $idx => $hText) {
            $this->writeSpreadsheetString($sheet1, $idx + 1, $headerRow1, $hText);
        }
        $lastCol1 = Coordinate::stringFromColumnIndex($colCount1);
        $sheet1->getStyle('A' . $headerRow1 . ':' . $lastCol1 . $headerRow1)->applyFromArray($headerStyle);
        $sheet1->getRowDimension($headerRow1)->setRowHeight(24);

        $rowNum = $headerRow1 + 1;
        $statusKeys = array_keys($statusColumns);
        foreach ($report['byType'] as $i => $tRow) {
            $this->writeSpreadsheetString($sheet1, 1, $rowNum, $tRow['type_name']);
            $col = 2;
            foreach ($statusKeys as $stCode) {
                $sheet1->setCellValueExplicit([$col, $rowNum], (int) ($tRow['statuses'][$stCode] ?? 0), DataType::TYPE_NUMERIC);
                $col++;
            }
            $sheet1->setCellValueExplicit([$col, $rowNum], (int) $tRow['total'], DataType::TYPE_NUMERIC);
            $sheet1->setCellValueExplicit([$col + 1, $rowNum], (float) $tRow['pct'], DataType::TYPE_NUMERIC);
            $sheet1->getStyle('A' . $rowNum . ':' . $lastCol1 . $rowNum)->applyFromArray($cellBorderStyle);
            if ($i % 2 === 1) {
                $sheet1->getStyle('A' . $rowNum . ':' . $lastCol1 . $rowNum)
                    ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
            }
            $rowNum++;
        }

        // Итоговая строка Листа 1
        $this->writeSpreadsheetString($sheet1, 1, $rowNum, 'Итого');
        $col = 2;
        foreach ($statusKeys as $stCode) {
            $sheet1->setCellValueExplicit([$col, $rowNum], (int) ($statusTotals[$stCode] ?? 0), DataType::TYPE_NUMERIC);
            $col++;
        }
        $sheet1->setCellValueExplicit([$col, $rowNum], (int) $kpis['total'], DataType::TYPE_NUMERIC);
        $sheet1->setCellValueExplicit([$col + 1, $rowNum], $kpis['total'] > 0 ? 100.0 : 0.0, DataType::TYPE_NUMERIC);
        $sheet1->getStyle('A' . $rowNum . ':' . $lastCol1 . $rowNum)->applyFromArray($totalRowStyle);
        $sheet1->freezePane('A' . ($headerRow1 + 1));
        $this->autoSizeWorksheetColumns($sheet1, $colCount1);

        // ===== Лист 2: По помещениям =====
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('По помещениям');
        $this->writeSpreadsheetString($sheet2, 1, 1, 'Распределение активных ТС по помещениям и кабинетам');
        $sheet2->getStyle('A1')->getFont()->setBold(true)->setSize(12);

        $headerRow2 = 3;
        $headers2 = ['Помещение / кабинет', 'Тип локации', 'Всего', 'В эксплуатации', 'На складе', 'Неисправно / ремонт', 'Списано', 'Доля, %'];
        $colCount2 = count($headers2);
        $lastCol2 = Coordinate::stringFromColumnIndex($colCount2);
        foreach ($headers2 as $idx => $hText) {
            $this->writeSpreadsheetString($sheet2, $idx + 1, $headerRow2, $hText);
        }
        $sheet2->getStyle('A' . $headerRow2 . ':' . $lastCol2 . $headerRow2)->applyFromArray($headerStyle);
        $sheet2->getRowDimension($headerRow2)->setRowHeight(24);

        $rowNum = $headerRow2 + 1;
        $locTotals = ['total' => 0, 'in_use' => 0, 'in_stock' => 0, 'faulty_repair' => 0, 'writeoff' => 0];
        foreach ($report['byLocation'] as $i => $lRow) {
            $this->writeSpreadsheetString($sheet2, 1, $rowNum, $lRow['location_name']);
            $this->writeSpreadsheetString($sheet2, 2, $rowNum, $lRow['location_type']);
            $sheet2->setCellValueExplicit([3, $rowNum], (int) $lRow['total'], DataType::TYPE_NUMERIC);
            $sheet2->setCellValueExplicit([4, $rowNum], (int) $lRow['in_use'], DataType::TYPE_NUMERIC);
            $sheet2->setCellValueExplicit([5, $rowNum], (int) $lRow['in_stock'], DataType::TYPE_NUMERIC);
            $sheet2->setCellValueExplicit([6, $rowNum], (int) $lRow['faulty_repair'], DataType::TYPE_NUMERIC);
            $sheet2->setCellValueExplicit([7, $rowNum], (int) $lRow['writeoff'], DataType::TYPE_NUMERIC);
            $sheet2->setCellValueExplicit([8, $rowNum], (float) $lRow['pct'], DataType::TYPE_NUMERIC);
            $sheet2->getStyle('A' . $rowNum . ':' . $lastCol2 . $rowNum)->applyFromArray($cellBorderStyle);
            if ($i % 2 === 1) {
                $sheet2->getStyle('A' . $rowNum . ':' . $lastCol2 . $rowNum)
                    ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
            }
            $locTotals['total'] += (int) $lRow['total'];
            $locTotals['in_use'] += (int) $lRow['in_use'];
            $locTotals['in_stock'] += (int) $lRow['in_stock'];
            $locTotals['faulty_repair'] += (int) $lRow['faulty_repair'];
            $locTotals['writeoff'] += (int) $lRow['writeoff'];
            $rowNum++;
        }

        $this->writeSpreadsheetString($sheet2, 1, $rowNum, 'Итого');
        $this->writeSpreadsheetString($sheet2, 2, $rowNum, '');
        $sheet2->setCellValueExplicit([3, $rowNum], $locTotals['total'], DataType::TYPE_NUMERIC);
        $sheet2->setCellValueExplicit([4, $rowNum], $locTotals['in_use'], DataType::TYPE_NUMERIC);
        $sheet2->setCellValueExplicit([5, $rowNum], $locTotals['in_stock'], DataType::TYPE_NUMERIC);
        $sheet2->setCellValueExplicit([6, $rowNum], $locTotals['faulty_repair'], DataType::TYPE_NUMERIC);
        $sheet2->setCellValueExplicit([7, $rowNum], $locTotals['writeoff'], DataType::TYPE_NUMERIC);
        $sheet2->setCellValueExplicit([8, $rowNum], $locTotals['total'] > 0 ? 100.0 : 0.0, DataType::TYPE_NUMERIC);
        $sheet2->getStyle('A' . $rowNum . ':' . $lastCol2 . $rowNum)->applyFromArray($totalRowStyle);
        $sheet2->freezePane('A' . ($headerRow2 + 1));
        $this->autoSizeWorksheetColumns($sheet2, $colCount2);

        // ===== Лист 3: Гарантия и контроль =====
        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle('Гарантия и контроль');
        $title3 = 'Риски и контроль: гарантия (истекла / ≤60 дн.) и техника без МОЛ (вне склада)';
        if (!empty($report['risksTruncated'])) {
            $title3 .= ' — показаны первые 2000 записей';
        }
        $this->writeSpreadsheetString($sheet3, 1, 1, $title3);
        $sheet3->getStyle('A1')->getFont()->setBold(true)->setSize(12);

        $headerRow3 = 3;
        $headers3 = ['№', 'Код актива', 'Инв. №', 'Наименование', 'Тип ТС', 'Категория', 'Статус', 'Помещение', 'МОЛ', 'Гарантия до', 'Причина контроля'];
        $colCount3 = count($headers3);
        $lastCol3 = Coordinate::stringFromColumnIndex($colCount3);
        foreach ($headers3 as $idx => $hText) {
            $this->writeSpreadsheetString($sheet3, $idx + 1, $headerRow3, $hText);
        }
        $sheet3->getStyle('A' . $headerRow3 . ':' . $lastCol3 . $headerRow3)->applyFromArray($headerStyle);
        $sheet3->getRowDimension($headerRow3)->setRowHeight(24);

        $rowNum = $headerRow3 + 1;
        foreach ($report['riskItems'] as $idx => $item) {
            $sheet3->setCellValueExplicit([1, $rowNum], $idx + 1, DataType::TYPE_NUMERIC);
            $this->writeSpreadsheetString($sheet3, 2, $rowNum, $item['asset_code'] !== '' ? $item['asset_code'] : '—');
            $this->writeSpreadsheetString($sheet3, 3, $rowNum, $item['inventory_number'] !== '' ? $item['inventory_number'] : '—');
            $this->writeSpreadsheetString($sheet3, 4, $rowNum, $item['name']);
            $this->writeSpreadsheetString($sheet3, 5, $rowNum, $item['type_name']);
            $this->writeSpreadsheetString($sheet3, 6, $rowNum, $item['category_label']);
            $this->writeSpreadsheetString($sheet3, 7, $rowNum, $item['status_name']);
            $this->writeSpreadsheetString($sheet3, 8, $rowNum, $item['location_name']);
            $this->writeSpreadsheetString($sheet3, 9, $rowNum, $item['responsible_name']);
            $this->writeSpreadsheetString($sheet3, 10, $rowNum, $item['warranty_until']);
            $this->writeSpreadsheetString($sheet3, 11, $rowNum, $item['reason']);

            $sheet3->getStyle('A' . $rowNum . ':' . $lastCol3 . $rowNum)->applyFromArray($cellBorderStyle);
            if ($item['severity'] === 'expired') {
                $sheet3->getStyle('A' . $rowNum . ':' . $lastCol3 . $rowNum)
                    ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEE2E2');
            } elseif ($item['severity'] === 'expiring') {
                $sheet3->getStyle('A' . $rowNum . ':' . $lastCol3 . $rowNum)
                    ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEF3C7');
            } elseif ($idx % 2 === 1) {
                $sheet3->getStyle('A' . $rowNum . ':' . $lastCol3 . $rowNum)
                    ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
            }
            $rowNum++;
        }
        $sheet3->freezePane('A' . ($headerRow3 + 1));
        $this->autoSizeWorksheetColumns($sheet3, $colCount3);

        // ===== Лист 4: ОС и МЦ.04 =====
        $sheet4 = $spreadsheet->createSheet();
        $sheet4->setTitle('ОС и МЦ.04');
        $this->writeSpreadsheetString($sheet4, 1, 1, 'Учётные категории активного парка (ОС и МЦ.04)');
        $sheet4->getStyle('A1')->getFont()->setBold(true)->setSize(12);

        $headerRow4 = 3;
        $headers4 = ['Категория учёта', 'Префикс кода', 'Всего', 'Доля, %', 'В эксплуатации', 'На складе', 'В ремонте', 'Неисправно', 'Списано'];
        $colCount4 = count($headers4);
        $lastCol4 = Coordinate::stringFromColumnIndex($colCount4);
        foreach ($headers4 as $idx => $hText) {
            $this->writeSpreadsheetString($sheet4, $idx + 1, $headerRow4, $hText);
        }
        $sheet4->getStyle('A' . $headerRow4 . ':' . $lastCol4 . $headerRow4)->applyFromArray($headerStyle);
        $sheet4->getRowDimension($headerRow4)->setRowHeight(24);

        $rowNum = $headerRow4 + 1;
        foreach ($report['byCategory'] as $i => $cRow) {
            $this->writeSpreadsheetString($sheet4, 1, $rowNum, $cRow['label']);
            $this->writeSpreadsheetString($sheet4, 2, $rowNum, $cRow['prefix']);
            $sheet4->setCellValueExplicit([3, $rowNum], (int) $cRow['total'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([4, $rowNum], (float) $cRow['pct'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([5, $rowNum], (int) $cRow['in_use'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([6, $rowNum], (int) $cRow['in_stock'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([7, $rowNum], (int) $cRow['in_repair'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([8, $rowNum], (int) $cRow['faulty'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([9, $rowNum], (int) $cRow['writeoff'], DataType::TYPE_NUMERIC);
            $sheet4->getStyle('A' . $rowNum . ':' . $lastCol4 . $rowNum)->applyFromArray($cellBorderStyle);
            if ($i % 2 === 1) {
                $sheet4->getStyle('A' . $rowNum . ':' . $lastCol4 . $rowNum)
                    ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
            }
            $rowNum++;
        }

        $this->writeSpreadsheetString($sheet4, 1, $rowNum, 'Итого');
        $this->writeSpreadsheetString($sheet4, 2, $rowNum, '');
        $sheet4->setCellValueExplicit([3, $rowNum], (int) $kpis['total'], DataType::TYPE_NUMERIC);
        $sheet4->setCellValueExplicit([4, $rowNum], $kpis['total'] > 0 ? 100.0 : 0.0, DataType::TYPE_NUMERIC);
        $sheet4->setCellValueExplicit([5, $rowNum], (int) $kpis['in_use'], DataType::TYPE_NUMERIC);
        $sheet4->setCellValueExplicit([6, $rowNum], (int) $kpis['in_stock'], DataType::TYPE_NUMERIC);
        $sheet4->setCellValueExplicit([7, $rowNum], (int) $kpis['in_repair'], DataType::TYPE_NUMERIC);
        $sheet4->setCellValueExplicit([8, $rowNum], (int) $kpis['faulty'], DataType::TYPE_NUMERIC);
        $sheet4->setCellValueExplicit([9, $rowNum], (int) $kpis['writeoff'], DataType::TYPE_NUMERIC);
        $sheet4->getStyle('A' . $rowNum . ':' . $lastCol4 . $rowNum)->applyFromArray($totalRowStyle);

        // Вторая таблица на Листе 4: ОС и МЦ.04 в разрезе типов ТС
        $subHeaderRow = $rowNum + 2;
        $this->writeSpreadsheetString($sheet4, 1, $subHeaderRow, 'Разбивка ОС и МЦ.04 по типам техники');
        $sheet4->getStyle('A' . $subHeaderRow)->getFont()->setBold(true)->setSize(11);
        $subHeaderRow++;
        $subHeaders4 = ['Тип ТС', 'ОС (шт.)', 'МЦ.04 (шт.)', 'Всего (шт.)', 'Доля МЦ.04, %'];
        foreach ($subHeaders4 as $idx => $hText) {
            $this->writeSpreadsheetString($sheet4, $idx + 1, $subHeaderRow, $hText);
        }
        $sheet4->getStyle('A' . $subHeaderRow . ':E' . $subHeaderRow)->applyFromArray($headerStyle);
        $sheet4->getRowDimension($subHeaderRow)->setRowHeight(22);

        $rowNum = $subHeaderRow + 1;
        foreach ($report['categoryByType'] as $i => $ctRow) {
            $this->writeSpreadsheetString($sheet4, 1, $rowNum, $ctRow['type_name']);
            $sheet4->setCellValueExplicit([2, $rowNum], (int) $ctRow['os_count'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([3, $rowNum], (int) $ctRow['mc04_count'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([4, $rowNum], (int) $ctRow['total'], DataType::TYPE_NUMERIC);
            $sheet4->setCellValueExplicit([5, $rowNum], (float) $ctRow['mc04_pct'], DataType::TYPE_NUMERIC);
            $sheet4->getStyle('A' . $rowNum . ':E' . $rowNum)->applyFromArray($cellBorderStyle);
            if ($i % 2 === 1) {
                $sheet4->getStyle('A' . $rowNum . ':E' . $rowNum)
                    ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
            }
            $rowNum++;
        }

        $sheet4->freezePane('A' . ($headerRow4 + 1));
        $this->autoSizeWorksheetColumns($sheet4, $colCount4);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Записывает строковое значение в ячейку PhpSpreadsheet с защитой от Excel Formula Injection.
     *
     * @param mixed $value
     */
    private function writeSpreadsheetString(Worksheet $sheet, int $col, int $row, $value): void
    {
        $sheet->setCellValueExplicit(
            [$col, $row],
            $this->neutralizeSpreadsheetValue($value),
            DataType::TYPE_STRING
        );
    }

    private function autoSizeWorksheetColumns(Worksheet $sheet, int $columnCount): void
    {
        for ($col = 1; $col <= $columnCount; $col++) {
            $colLetter = Coordinate::stringFromColumnIndex($col);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }
        $sheet->calculateColumnWidths();
        for ($col = 1; $col <= $columnCount; $col++) {
            $colLetter = Coordinate::stringFromColumnIndex($col);
            $dim = $sheet->getColumnDimension($colLetter);
            $width = (float) $dim->getWidth();
            if ($width < 10) {
                $dim->setAutoSize(false);
                $dim->setWidth(12);
            } elseif ($width > 48) {
                $dim->setAutoSize(false);
                $dim->setWidth(48);
            }
        }
    }

    /**
     * Конвертирует HTML-документ в PDF через Dompdf в полностью офлайн-режиме.
     */
    private function renderHtmlToPdf(string $html, string $paper = 'A4', string $orientation = 'portrait'): string
    {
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
        $dompdf->setPaper($paper, $orientation);
        $dompdf->render();

        return (string) $dompdf->output();
    }

    public function actionImportTemplateXlsx()
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $headers = ['inventory_number', 'name', 'responsible_user_id', 'location_id', 'status_id', 'description'];
        foreach ($headers as $idx => $header) {
            $sheet->setCellValueExplicit(
                [$idx + 1, 1],
                $this->neutralizeSpreadsheetValue($header),
                DataType::TYPE_STRING
            );
        }
        $sampleRow = ['INV-00001', 'Системный блок 01', '', '1', '1', 'пример'];
        foreach ($sampleRow as $idx => $val) {
            $sheet->setCellValueExplicit(
                [$idx + 1, 2],
                $this->neutralizeSpreadsheetValue($val),
                DataType::TYPE_STRING
            );
        }

        $tmpBase = tempnam(sys_get_temp_dir(), 'ias_xlsx_');
        if ($tmpBase === false) {
            throw new \RuntimeException('Не удалось создать временный файл шаблона.');
        }
        $file = $tmpBase . '.xlsx';
        @unlink($tmpBase);
        (new Xlsx($spreadsheet))->save($file);

        $response = Yii::$app->response;
        $response->on(Response::EVENT_AFTER_SEND, static function () use ($file): void {
            if (is_file($file)) {
                @unlink($file);
            }
        });

        return $response->sendFile($file, 'equipment_import_template.xlsx');
    }

    public function actionImportPreview()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $upload = UploadedFile::getInstanceByName('import_file');
        if (!$upload) {
            return ['success' => false, 'message' => 'Файл импорта не передан.'];
        }
        if ($upload->error !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'Ошибка загрузки файла импорта.'];
        }
        if ((int) $upload->size <= 0 || (int) $upload->size > self::IMPORT_MAX_SIZE_BYTES) {
            return ['success' => false, 'message' => 'Размер файла импорта не должен превышать 15 МБ.'];
        }

        $ext = strtolower((string) $upload->extension);
        $allowedMimes = [
            'xlsx' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
            ],
            'xls' => [
                'application/vnd.ms-excel',
                'application/vnd.ms-office',
                'application/CDFV2',
                'application/x-ole-storage',
            ],
        ];
        if (!isset($allowedMimes[$ext])) {
            return ['success' => false, 'message' => 'Допустимы только файлы формата XLSX или XLS.'];
        }

        $detectedMime = is_file($upload->tempName)
            ? FileHelper::getMimeType($upload->tempName, null, false)
            : null;
        if ($detectedMime === null || !in_array($detectedMime, $allowedMimes[$ext], true)) {
            return ['success' => false, 'message' => 'Недопустимый тип содержимого файла импорта.'];
        }

        try {
            $reader = IOFactory::createReader($ext === 'xls' ? 'Xls' : 'Xlsx');
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($upload->tempName);
        } catch (\Throwable $e) {
            Yii::error('ArmController::actionImportPreview failed: ' . $e->getMessage(), __METHOD__);
            return ['success' => false, 'message' => 'Не удалось прочитать файл импорта.'];
        }
        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();
        $rows = [];
        $errors = [];
        for ($r = 2; $r <= $highestRow; $r++) {
            $inventory = trim((string) $sheet->getCell([1, $r])->getValue());
            $name = trim((string) $sheet->getCell([2, $r])->getValue());
            $locationId = (int) $sheet->getCell([4, $r])->getValue();
            $statusId = (int) $sheet->getCell([5, $r])->getValue();
            if ($inventory === '' || $name === '') {
                $errors[] = ['row' => $r, 'message' => 'Пустой inventory_number или name'];
                continue;
            }
            if (!Location::find()->where(['id' => $locationId])->exists()) {
                $errors[] = ['row' => $r, 'message' => 'Не найдено помещение'];
                continue;
            }
            if (!DicEquipmentStatus::find()->where(['id' => $statusId])->exists()) {
                $errors[] = ['row' => $r, 'message' => 'Не найден статус'];
                continue;
            }
            $rows[] = [
                'inventory_number' => $inventory,
                'name' => $name,
                'responsible_user_id' => (int) $sheet->getCell([3, $r])->getValue() ?: null,
                'location_id' => $locationId,
                'status_id' => $statusId,
                'description' => trim((string) $sheet->getCell([6, $r])->getValue()),
            ];
        }
        return ['success' => true, 'rows' => $rows, 'errors' => $errors];
    }

    public function actionImportApply()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $rows = Yii::$app->request->post('rows', []);
        if (is_string($rows)) {
            $decoded = json_decode($rows, true);
            if (is_array($decoded)) {
                $rows = $decoded;
            }
        }
        if (!is_array($rows) || empty($rows)) {
            return ['success' => false, 'message' => 'Нет данных для импорта.'];
        }

        $ok = 0;
        $errors = [];
        $transaction = Yii::$app->db->beginTransaction();
        try {
            foreach ($rows as $row) {
                $model = Equipment::findOne(['inventory_number' => (string) ($row['inventory_number'] ?? '')]);
                if (!$model) {
                    $model = new Equipment();
                    $model->inventory_number = (string) $row['inventory_number'];
                }
                $model->name = (string) $row['name'];
                $model->responsible_user_id = $row['responsible_user_id'] !== null ? (int) $row['responsible_user_id'] : null;
                $model->location_id = (int) $row['location_id'];
                $model->status_id = (int) $row['status_id'];
                $model->description = (string) ($row['description'] ?? '');
                if (!$model->save(false)) {
                    $errors[] = ['inventory_number' => $row['inventory_number'] ?? '', 'message' => 'Ошибка сохранения'];
                    continue;
                }
                $ok++;
                UserEquipmentCardService::ensureCardForUser((int) $model->responsible_user_id);
            }

            $log = new EquipmentImportLog();
            $log->uploaded_by = Yii::$app->user->id;
            $log->file_name = 'manual_apply_' . date('Ymd_His') . '.xlsx';
            $log->total_rows = count($rows);
            $log->valid_rows = $ok;
            $log->error_rows = count($errors);
            $log->status = empty($errors) ? 'applied' : 'applied_with_errors';
            $log->payload_json = json_encode(['errors' => $errors], JSON_UNESCAPED_UNICODE);
            $log->save(false);

            $transaction->commit();
            return ['success' => true, 'imported' => $ok, 'errors' => $errors];
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('ArmController::actionImportApply failed: ' . $e->getMessage(), __METHOD__);
            return ['success' => false, 'message' => 'Ошибка применения импорта.'];
        }
    }

    private function isEquipmentFinalStatus(Equipment $equipment): bool
    {
        $status = $equipment->equipmentStatus;
        if ($status === null && $equipment->status_id) {
            $status = DicEquipmentStatus::findOne((int) $equipment->status_id);
        }
        if ($status === null) {
            return false;
        }

        return (bool) $status->is_final || (string) $status->status_code === 'writeoff';
    }

    private function isCompatibleLinkChild(Equipment $child, string $linkType): bool
    {
        if ($linkType === EquipmentLink::TYPE_MONITOR) {
            return EquipmentKitHelper::isMonitorEquipment($child);
        }
        if ($linkType === EquipmentLink::TYPE_UPS) {
            return EquipmentKitHelper::isUpsEquipment($child);
        }
        if ($linkType === EquipmentLink::TYPE_DISK) {
            if ($this->isHostEquipment($child)
                || EquipmentKitHelper::isMonitorEquipment($child)
                || EquipmentKitHelper::isUpsEquipment($child)
            ) {
                return false;
            }
            $typeLower = mb_strtolower(trim((string) $child->equipment_type), 'UTF-8');
            $nameLower = mb_strtolower(trim((string) $child->name), 'UTF-8');
            foreach (['диск', 'накопител', 'hdd', 'ssd', 'nvme', 'disk', 'drive', 'storage'] as $pattern) {
                if (($typeLower !== '' && mb_strpos($typeLower, $pattern, 0, 'UTF-8') !== false)
                    || ($nameLower !== '' && mb_strpos($nameLower, $pattern, 0, 'UTF-8') !== false)
                ) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    /**
     * Проверяет, создаст ли связь parent -> child цикл в графе equipment_links.
     */
    private function wouldCreateEquipmentLinkCycle(int $parentId, int $childId): bool
    {
        if ($parentId === $childId) {
            return true;
        }
        if (Yii::$app->db->getTableSchema('equipment_links', false) === null) {
            return false;
        }

        $visited = [$parentId => true];
        $frontier = [$parentId];
        $depth = 0;

        while ($frontier !== [] && $depth < 20) {
            $ancestors = EquipmentLink::find()
                ->select('parent_equipment_id')
                ->where(['child_equipment_id' => $frontier])
                ->column();
            $next = [];
            foreach ($ancestors as $ancestorRaw) {
                $ancestorId = (int) $ancestorRaw;
                if ($ancestorId === $childId) {
                    return true;
                }
                if ($ancestorId > 0 && !isset($visited[$ancestorId])) {
                    $visited[$ancestorId] = true;
                    $next[] = $ancestorId;
                }
            }
            $frontier = $next;
            $depth++;
        }

        return false;
    }

    /**
     * Нейтрализация формул Excel/CSV (=, +, -, @, \t, \r) при экспорте.
     *
     * @param mixed $value
     */
    private function neutralizeSpreadsheetValue($value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && preg_match('/^(?:[\t\r]|[\t\r ]*[=+\-@])/u', $str)) {
            return "'" . $str;
        }

        return $str;
    }

    private function ensureCanAccessEquipment(Equipment $model): void
    {
        $user = Yii::$app->user->identity;
        if (!$user) {
            throw new \yii\web\ForbiddenHttpException('Доступ запрещён.');
        }
        // Руководитель и сотрудник техподдержки — просмотр любой карточки в разделе «Учёт ТС».
        if ($user->canAccessArm()) {
            return;
        }
        if ($model->responsible_user_id !== null && (int) $model->responsible_user_id === (int) $user->id) {
            return;
        }
        throw new \yii\web\ForbiddenHttpException('Нет доступа к этой карточке актива.');
    }

    private function ensureCanEditEquipment(Equipment $model): void
    {
        $this->ensureCanAccessEquipment($model);
        $user = Yii::$app->user->identity;
        if ($user && $user->isAdministrator()) {
            return;
        }
        if ($user && (int) $model->responsible_user_id === (int) $user->id) {
            return;
        }
        throw new \yii\web\ForbiddenHttpException('Нет прав на редактирование этой техники.');
    }

    /**
     * @param int $id
     * @return Equipment
     * @throws NotFoundHttpException
     */
    protected function findModel(int $id): Equipment
    {
        if (($model = Equipment::findOne($id)) !== null) {
            return $model;
        }
        throw new NotFoundHttpException('Техника не найдена.');
    }
}
