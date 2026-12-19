<?php

namespace app\controllers;

use app\components\AuditLog;
use app\models\entities\AuditEvent;
use app\models\entities\Users;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yii;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\Response;

/**
 * Просмотр и экспорт журнала аудита (только для администраторов).
 * Список событий отображается в AG Grid; данные — actionGetGridData.
 */
class AuditController extends Controller
{
    private const GRID_ROW_LIMIT = 10000;
    private const EXPORT_ROW_LIMIT = 20000;

    public function behaviors()
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@'],
                        'matchCallback' => function () {
                            return Yii::$app->user->identity && Yii::$app->user->identity->isAdministrator();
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
                    'index' => ['GET'],
                    'get-grid-data' => ['GET'],
                    'export-xlsx' => ['GET'],
                    'export-csv' => ['GET'],
                ],
            ],
        ];
    }

    /**
     * Группированный справочник операций для фильтра и подписей.
     *
     * @return array<string, array<string, string>>
     */
    public static function getActionTypeGroups(): array
    {
        return [
            'Авторизация' => [
                'auth.login_success' => 'Вход в систему (успешно)',
                'auth.login_failed' => 'Неудачная попытка входа',
                'auth.logout' => 'Выход из системы',
            ],
            'Технические средства (ТС)' => [
                'equipment.create' => 'Создание ТС',
                'equipment.update' => 'Изменение ТС',
                'equipment.delete' => 'Удаление ТС',
                'equipment.reassign' => 'Переназначение ТС',
                'equipment.secret_reveal' => 'Просмотр пароля ТС',
                'equipment.move_to_warehouse' => 'Перемещение ТС на склад',
                'equipment.issue_from_warehouse' => 'Выдача ТС со склада',
                'equipment.issue_kit' => 'Выдача комплекта ТС',
                'equipment.replace_from_warehouse' => 'Замена ТС со склада',
                'equipment.delivery_post' => 'Оприходование ТС из поставки',
                'equipment.passport' => 'Печать паспорта ТС',
                'equipment.export_fleet_summary' => 'Экспорт сводного отчёта по парку ТС',
            ],
            'Карточки, поставки и инвентаризация' => [
                'card.sign' => 'Подпись карточки закрепления',
                'delivery.post' => 'Проведение поставки',
                'delivery.export_act' => 'Экспорт акта поставки',
                'inventory.export_act_pdf' => 'Экспорт акта инвентаризации (PDF/HTML)',
            ],
            'Заявки' => [
                'task.create' => 'Создание заявки',
                'task.update' => 'Обновление заявки',
                'task.delete' => 'Удаление заявки',
                'task.change_status' => 'Изменение статуса заявки',
                'task.assign_executor' => 'Назначение исполнителя заявки',
                'task.update_comment' => 'Изменение комментария заявки',
                'attachment.delete' => 'Удаление вложения',
            ],
            'Внутренние задачи' => [
                'work_task.create' => 'Создание задачи',
                'work_task.transition' => 'Смена статуса задачи',
                'work_task.assign' => 'Назначение задачи',
                'work_task.add_executor' => 'Добавление исполнителя задачи',
                'work_task.remove_executor' => 'Снятие исполнителя задачи',
                'work_task.comment' => 'Комментарий к задаче',
                'work_task.bulk_confirm' => 'Массовое подтверждение задач',
                'work_task.delete' => 'Удаление задачи',
            ],
            'Пользователи' => [
                'user.create' => 'Создание пользователя',
                'user.update' => 'Изменение пользователя',
                'user.delete' => 'Удаление пользователя',
                'user.profile_update' => 'Обновление профиля',
                'user.reset_password' => 'Сброс пароля пользователя',
            ],
            'ПО, лицензии и справочник' => [
                'software.create' => 'Добавление ПО',
                'software.update' => 'Изменение ПО',
                'software.delete' => 'Удаление ПО',
                'license.create' => 'Добавление лицензии',
                'license.update' => 'Изменение лицензии',
                'license.delete' => 'Удаление лицензии',
                'equipment_software.create' => 'Установка ПО на ТС',
                'equipment_software.delete' => 'Удаление ПО с ТС',
                'phone_directory.create' => 'Добавление контакта справочника',
                'phone_directory.update' => 'Изменение контакта справочника',
                'phone_directory.delete' => 'Удаление контакта справочника',
                'phone_directory.sync_from_users' => 'Синхронизация справочника',
            ],
            'Система и аудит' => [
                'audit.export' => 'Экспорт журнала аудита',
            ],
        ];
    }

    /**
     * Плоский справочник русских подписей операций.
     *
     * @return array<string, string>
     */
    public static function getActionLabels(): array
    {
        $labels = [];
        foreach (self::getActionTypeGroups() as $groupItems) {
            foreach ($groupItems as $code => $label) {
                $labels[$code] = $label;
            }
        }
        $labels['user.password_reset'] = 'Сброс пароля пользователя';

        return $labels;
    }

    /**
     * Справочник русских подписей типов объектов.
     *
     * @return array<string, string>
     */
    public static function getObjectLabels(): array
    {
        return [
            'task' => 'Заявка',
            'work_task' => 'Задача',
            'user' => 'Пользователь',
            'attachment' => 'Вложение',
            'equipment' => 'Актив',
            'software' => 'ПО',
            'license' => 'Лицензия',
            'equipment_software' => 'ПО на технике',
            'phone_directory' => 'Телефонный справочник',
            'card' => 'Карточка закрепления',
            'delivery' => 'Поставка',
            'equipment_deliveries' => 'Поставка',
            'auth' => 'Авторизация',
            'inventory' => 'Инвентаризация',
            'reference' => 'НСИ',
            'system' => 'Система',
        ];
    }

    /**
     * Справочник русских подписей статусов результата (включая алиасы).
     *
     * @return array<string, string>
     */
    public static function getStatusLabels(): array
    {
        return [
            'success' => 'Успешно',
            'ok' => 'Успешно',
            'error' => 'Ошибка',
            'failed' => 'Ошибка',
            'fail' => 'Ошибка',
            'denied' => 'Отказано',
            'forbidden' => 'Отказано',
            'warning' => 'Предупреждение',
        ];
    }

    /**
     * Единый словарь подписей для фронтенда и экспорта.
     *
     * @return array{actions: array<string, string>, objects: array<string, string>, statuses: array<string, string>}
     */
    public static function getAuditLabels(): array
    {
        return [
            'actions' => self::getActionLabels(),
            'objects' => self::getObjectLabels(),
            'statuses' => self::getStatusLabels(),
        ];
    }

    public static function resolveActionLabel(?string $code): string
    {
        $code = trim((string) ($code ?? ''));
        if ($code === '') {
            return '—';
        }
        $labels = self::getActionLabels();

        return $labels[$code] ?? $code;
    }

    public static function resolveObjectLabel(?string $code): string
    {
        $code = trim((string) ($code ?? ''));
        if ($code === '') {
            return '—';
        }
        $labels = self::getObjectLabels();

        return $labels[$code] ?? $code;
    }

    public static function resolveStatusLabel(?string $status): string
    {
        $raw = trim((string) ($status ?? ''));
        if ($raw === '') {
            return '—';
        }
        $key = strtolower($raw);
        $labels = self::getStatusLabels();

        return $labels[$key] ?? $raw;
    }

    /**
     * Список событий с фильтрами. Данные для AG Grid.
     */
    public function actionGetGridData()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        try {
            $query = $this->buildFilteredQuery();
            $totalMatched = (int) (clone $query)->count();
            $models = $query
                ->with('actor')
                ->orderBy(['event_time' => SORT_DESC, 'id' => SORT_DESC])
                ->limit(self::GRID_ROW_LIMIT)
                ->all();

            $data = [];
            foreach ($models as $model) {
                $row = [
                    'id' => $model->id,
                    'event_time' => $model->event_time,
                    'actor_name' => $model->actor ? $model->actor->full_name : '—',
                    'action_type' => $model->action_type,
                    'object_type' => $model->object_type,
                    'object_id' => $model->object_id,
                    'result_status' => $model->result_status,
                    'payload' => $model->payload ?? '',
                    'error_message' => isset($model->error_message) ? (string) $model->error_message : '',
                ];
                if ($model->hasAttribute('source_ip')) {
                    $row['ip_address'] = (string) ($model->getAttribute('source_ip') ?? '');
                }
                $data[] = $row;
            }

            $shown = count($data);

            return [
                'success' => true,
                'data' => $data,
                'total' => $shown,
                'total_matched' => $totalMatched,
                'truncated' => $totalMatched > $shown,
                'limit' => self::GRID_ROW_LIMIT,
            ];
        } catch (\Throwable $e) {
            Yii::error('AuditController::actionGetGridData failed: ' . $e->getMessage(), __METHOD__);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'data' => [],
                'total' => 0,
                'total_matched' => 0,
                'truncated' => false,
            ];
        }
    }

    /**
     * Экспорт отфильтрованного журнала аудита в Excel (.xlsx).
     */
    public function actionExportXlsx()
    {
        $filters = $this->extractFilters();
        $query = $this->buildFilteredQuery($filters);
        $models = $query
            ->with('actor')
            ->orderBy(['event_time' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(self::EXPORT_ROW_LIMIT)
            ->all();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Журнал аудита');

        $headers = $this->getExportHeaders();
        $colCount = count($headers);
        $lastColLetter = Coordinate::stringFromColumnIndex($colCount);

        $colWidths = [];
        foreach ($headers as $idx => $header) {
            $colNum = $idx + 1;
            $sheet->setCellValueExplicit(
                [$colNum, 1],
                $this->neutralizeSpreadsheetValue($header),
                DataType::TYPE_STRING
            );
            $colWidths[$colNum] = mb_strlen($header, 'UTF-8') + 4;
        }

        $sheet->getStyle("A1:{$lastColLetter}1")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 11,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1E293B'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'bottom' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '0F172A'],
                ],
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastColLetter}1");

        $rowNum = 2;
        foreach ($models as $model) {
            $values = $this->formatExportRow($model);
            foreach ($values as $idx => $val) {
                $colNum = $idx + 1;
                if ($idx === 0 && is_int($val)) {
                    $sheet->setCellValueExplicit([$colNum, $rowNum], $val, DataType::TYPE_NUMERIC);
                    $len = strlen((string) $val);
                } else {
                    $safe = $this->neutralizeSpreadsheetValue($val);
                    $sheet->setCellValueExplicit([$colNum, $rowNum], $safe, DataType::TYPE_STRING);
                    $len = mb_strlen($safe, 'UTF-8');
                }
                if ($len + 3 > $colWidths[$colNum]) {
                    $colWidths[$colNum] = $len + 3;
                }
            }
            $rowNum++;
        }

        $maxWidthByCol = [
            1 => 14, // ID
            2 => 22, // Время
            3 => 34, // Пользователь
            4 => 38, // Операция
            5 => 32, // Код операции
            6 => 24, // Объект
            7 => 18, // ID объекта
            8 => 18, // Статус
            9 => 55, // Детали (payload)
            10 => 42, // Ошибка
        ];
        foreach ($colWidths as $colNum => $width) {
            $maxW = $maxWidthByCol[$colNum] ?? 36;
            $clamped = max(10, min($width, $maxW));
            $colLetter = Coordinate::stringFromColumnIndex($colNum);
            $sheet->getColumnDimension($colLetter)->setWidth($clamped);
        }

        $tmpBase = tempnam(sys_get_temp_dir(), 'ias_audit_xlsx_');
        if ($tmpBase === false) {
            throw new \RuntimeException('Не удалось создать временный файл экспорта.');
        }
        $file = $tmpBase . '.xlsx';
        @unlink($tmpBase);

        (new Xlsx($spreadsheet))->save($file);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        AuditLog::log('audit.export', 'system', '', 'success', [
            'format' => 'xlsx',
            'rows' => count($models),
            'filters' => $filters,
        ]);

        $response = Yii::$app->response;
        $response->on(Response::EVENT_AFTER_SEND, static function () use ($file): void {
            if (is_file($file)) {
                @unlink($file);
            }
        });

        $filename = 'audit_log_' . date('Y-m-d_H-i-s') . '.xlsx';

        return $response->sendFile($file, $filename, [
            'mimeType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Экспорт отфильтрованного журнала аудита в CSV (.csv, UTF-8 BOM, разделитель ';').
     */
    public function actionExportCsv()
    {
        $filters = $this->extractFilters();
        $query = $this->buildFilteredQuery($filters);
        $models = $query
            ->with('actor')
            ->orderBy(['event_time' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(self::EXPORT_ROW_LIMIT)
            ->all();

        $tmpBase = tempnam(sys_get_temp_dir(), 'ias_audit_csv_');
        if ($tmpBase === false) {
            throw new \RuntimeException('Не удалось создать временный файл экспорта.');
        }
        $file = $tmpBase . '.csv';
        @unlink($tmpBase);

        $fp = fopen($file, 'wb');
        if ($fp === false) {
            throw new \RuntimeException('Не удалось открыть временный файл экспорта.');
        }

        try {
            fwrite($fp, "\xEF\xBB\xBF");

            $headers = array_map(
                fn (string $header): string => $this->neutralizeSpreadsheetValue($header),
                $this->getExportHeaders()
            );
            fputcsv($fp, $headers, ';', '"', '');

            foreach ($models as $model) {
                $row = $this->formatExportRow($model);
                $safeRow = array_map(
                    function ($val): string {
                        if (is_int($val)) {
                            return (string) $val;
                        }

                        return $this->neutralizeSpreadsheetValue($val);
                    },
                    $row
                );
                fputcsv($fp, $safeRow, ';', '"', '');
            }
        } finally {
            fclose($fp);
        }

        AuditLog::log('audit.export', 'system', '', 'success', [
            'format' => 'csv',
            'rows' => count($models),
            'filters' => $filters,
        ]);

        $response = Yii::$app->response;
        $response->on(Response::EVENT_AFTER_SEND, static function () use ($file): void {
            if (is_file($file)) {
                @unlink($file);
            }
        });

        $filename = 'audit_log_' . date('Y-m-d_H-i-s') . '.csv';

        return $response->sendFile($file, $filename, [
            'mimeType' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Извлечение и нормализация активных фильтров из GET.
     *
     * @return array<string, mixed>
     */
    private function extractFilters(): array
    {
        $req = Yii::$app->request;
        $filters = [];

        $from = trim((string) $req->get('from', ''));
        if ($this->isValidIsoDate($from)) {
            $filters['from'] = $from;
        }

        $to = trim((string) $req->get('to', ''));
        if ($this->isValidIsoDate($to)) {
            $filters['to'] = $to;
        }

        $actorRaw = trim((string) $req->get('actor_id', ''));
        if ($actorRaw !== '' && ctype_digit($actorRaw) && (int) $actorRaw > 0) {
            $filters['actor_id'] = (int) $actorRaw;
        }

        $actionType = trim((string) $req->get('action_type', ''));
        if ($actionType !== '') {
            $filters['action_type'] = $actionType;
        }

        $objectType = trim((string) $req->get('object_type', ''));
        if ($objectType !== '') {
            $filters['object_type'] = $objectType;
        }

        $resultStatus = strtolower(trim((string) $req->get('result_status', '')));
        if ($resultStatus !== '') {
            $filters['result_status'] = $resultStatus;
        }

        $objectId = trim((string) $req->get('object_id', ''));
        if ($objectId !== '') {
            $filters['object_id'] = $objectId;
        }

        return $filters;
    }

    /**
     * Построение запроса с учётом фильтров из GET.
     *
     * @param array<string, mixed>|null $filters
     */
    private function buildFilteredQuery(?array $filters = null): ActiveQuery
    {
        if ($filters === null) {
            $filters = $this->extractFilters();
        }

        $query = AuditEvent::find();

        if (!empty($filters['from'])) {
            $query->andWhere(['>=', 'event_time', $filters['from'] . ' 00:00:00']);
        }
        if (!empty($filters['to'])) {
            $query->andWhere(['<=', 'event_time', $filters['to'] . ' 23:59:59']);
        }
        if (isset($filters['actor_id'])) {
            $query->andWhere(['actor_id' => (int) $filters['actor_id']]);
        }
        if (!empty($filters['action_type'])) {
            $query->andWhere(['action_type' => $filters['action_type']]);
        }
        if (!empty($filters['object_type'])) {
            $query->andWhere(['object_type' => $filters['object_type']]);
        }
        if (!empty($filters['result_status'])) {
            $statusMap = [
                'success' => ['success', 'ok'],
                'ok' => ['success', 'ok'],
                'error' => ['error', 'fail', 'failed'],
                'fail' => ['error', 'fail', 'failed'],
                'failed' => ['error', 'fail', 'failed'],
                'denied' => ['denied', 'forbidden'],
                'forbidden' => ['denied', 'forbidden'],
            ];
            $statusKey = (string) $filters['result_status'];
            if (isset($statusMap[$statusKey])) {
                $query->andWhere(['in', 'result_status', $statusMap[$statusKey]]);
            } else {
                $query->andWhere(['result_status' => $statusKey]);
            }
        }
        if (!empty($filters['object_id'])) {
            $objectId = (string) $filters['object_id'];
            $castExpr = new Expression('CAST(object_id AS TEXT)');
            if (preg_match('/^\d+$/', $objectId) === 1) {
                $query->andWhere(['=', $castExpr, $objectId]);
            } else {
                $query->andWhere(['ilike', $castExpr, $objectId]);
            }
        }

        return $query;
    }

    /**
     * Проверка даты в строгом формате YYYY-MM-DD.
     */
    private function isValidIsoDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Заголовки столбцов экспорта XLSX/CSV.
     *
     * @return string[]
     */
    private function getExportHeaders(): array
    {
        return [
            'ID',
            'Время',
            'Пользователь',
            'Операция',
            'Код операции',
            'Объект',
            'ID объекта',
            'Статус',
            'Детали (payload)',
            'Ошибка',
        ];
    }

    /**
     * Форматирование одной строки экспорта для модели AuditEvent.
     *
     * @return array<int, int|string>
     */
    private function formatExportRow(AuditEvent $model): array
    {
        $payload = $model->payload;
        if (is_array($payload) || is_object($payload)) {
            $payloadText = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $payloadText = (string) ($payload ?? '');
        }

        return [
            (int) $model->id,
            (string) ($model->event_time ?? ''),
            $model->actor ? (string) $model->actor->full_name : '—',
            self::resolveActionLabel($model->action_type),
            (string) ($model->action_type ?? ''),
            self::resolveObjectLabel($model->object_type),
            (string) ($model->object_id ?? ''),
            self::resolveStatusLabel($model->result_status),
            $payloadText,
            isset($model->error_message) ? (string) $model->error_message : '',
        ];
    }

    /**
     * Защита от Excel/CSV Formula Injection (=, +, -, @, \t, \r).
     *
     * @param mixed $value
     */
    private function neutralizeSpreadsheetValue($value): string
    {
        $str = (string) ($value ?? '');
        if ($str === '') {
            return '';
        }

        $trimmed = ltrim($str, " \t\r\n");
        $firstRaw = $str[0];
        $firstTrimmed = $trimmed !== '' ? $trimmed[0] : '';

        if (
            in_array($firstRaw, ['=', '+', '-', '@', "\t", "\r"], true)
            || in_array($firstTrimmed, ['=', '+', '-', '@'], true)
        ) {
            return "'" . $str;
        }

        return $str;
    }

    public function actionIndex()
    {
        $users = Users::find()->select(['full_name', 'id'])->indexBy('id')->orderBy('full_name')->column();

        return $this->render('index', [
            'users' => $users,
        ]);
    }
}
