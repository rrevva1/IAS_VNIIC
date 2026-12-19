<?php

namespace app\models\entities;

use Yii;
use yii\db\ActiveRecord;
use yii\helpers\FileHelper;
use yii\web\UploadedFile;

/**
 * Модель для таблицы "desk_attachments" (схема tech_accounting).
 *
 * @property int $id
 * @property string $storage_path
 * @property string $original_name
 * @property string|null $file_extension
 * @property string|null $mime_type
 * @property int $size_bytes
 * @property int|null $uploaded_by
 * @property string $uploaded_at
 */
class DeskAttachments extends ActiveRecord
{
    public const MAX_UPLOAD_SIZE_BYTES = 15728640; // 15 MB

    /** @var array<string, string[]> */
    private const MIME_ALLOWLIST_BY_EXTENSION = [
        'png' => ['image/png'],
        'jpg' => ['image/jpeg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'txt' => ['text/plain'],
    ];
    /**
     * Совместимость: старые поля path/name/extension маппятся на storage_path/original_name/file_extension.
     */
    public function getPath()
    {
        return $this->storage_path;
    }

    public function getName()
    {
        return $this->original_name;
    }

    public function getExtension()
    {
        return $this->file_extension;
    }

    public static function tableName()
    {
        return 'desk_attachments';
    }

    public function rules()
    {
        return [
            [['storage_path', 'original_name', 'size_bytes'], 'required'],
            [['storage_path'], 'string', 'max' => 1000],
            [['original_name'], 'string', 'max' => 255],
            [['file_extension'], 'string', 'max' => 20],
            [['mime_type'], 'string', 'max' => 150],
            [['size_bytes'], 'integer', 'min' => 0],
            [['uploaded_by'], 'integer'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'storage_path' => 'Путь',
            'original_name' => 'Имя файла',
            'file_extension' => 'Расширение',
            'size_bytes' => 'Размер',
            'uploaded_at' => 'Дата загрузки',
        ];
    }

    /**
     * Каталог хранения вложений (вне web/).
     */
    public static function getUploadBasePath(): string
    {
        $base = Yii::getAlias('@uploads');
        if (!is_dir($base)) {
            mkdir($base, 0755, true);
        }

        return $base;
    }

    /**
     * Относительный путь в БД (формат /uploads/{category}/file).
     */
    public static function buildStoragePath(string $category, string $fileName): string
    {
        return '/uploads/' . trim($category, '/') . '/' . $fileName;
    }

    /**
     * Абсолютный путь к файлу на диске по storage_path из БД с проверкой realpath() внутри @uploads.
     */
    public static function resolveStoragePath(string $storagePath): string
    {
        if ($storagePath === '' || strpos($storagePath, "\0") !== false) {
            throw new \InvalidArgumentException('Недопустимый путь к файлу вложения.');
        }

        $normalized = str_replace('\\', '/', trim($storagePath));
        if (strpos($normalized, '/') !== 0) {
            $normalized = '/' . $normalized;
        }
        if (strncmp($normalized, '/uploads/', 9) !== 0) {
            throw new \InvalidArgumentException('Путь вложения выходит за пределы каталога загрузок.');
        }

        $relative = substr($normalized, strlen('/uploads/'));
        if ($relative === '' || strpos($relative, ':') !== false) {
            throw new \InvalidArgumentException('Недопустимый относительный путь к файлу вложения.');
        }

        $segments = explode('/', $relative);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException('Обнаружен обход каталогов в пути вложения.');
            }
        }

        $baseReal = realpath(self::getUploadBasePath());
        if ($baseReal === false) {
            throw new \RuntimeException('Каталог загрузок недоступен.');
        }

        $candidate = $baseReal . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);

        if (file_exists($candidate)) {
            $resolved = realpath($candidate);
            if ($resolved === false || !self::isPathInsideDirectory($resolved, $baseReal, false)) {
                throw new \InvalidArgumentException('Путь к файлу выходит за пределы каталога @uploads.');
            }

            return $resolved;
        }

        $parentDir = dirname($candidate);
        $parentReal = realpath($parentDir);
        if ($parentReal === false || !self::isPathInsideDirectory($parentReal, $baseReal, true)) {
            throw new \InvalidArgumentException('Целевой каталог файла выходит за пределы @uploads.');
        }

        return $parentReal . DIRECTORY_SEPARATOR . basename($candidate);
    }

    private static function isPathInsideDirectory(string $path, string $baseDir, bool $allowEqual): bool
    {
        $normPath = rtrim($path, DIRECTORY_SEPARATOR);
        $normBase = rtrim($baseDir, DIRECTORY_SEPARATOR);

        if (DIRECTORY_SEPARATOR === '\\') {
            $normPath = strtolower($normPath);
            $normBase = strtolower($normBase);
        }

        if ($allowEqual && $normPath === $normBase) {
            return true;
        }

        return strncmp($normPath, $normBase . DIRECTORY_SEPARATOR, strlen($normBase) + 1) === 0;
    }

    public static function ensureUploadDirectory(string $category): string
    {
        $cleanCategory = trim(str_replace('\\', '/', $category), '/');
        if ($cleanCategory === '' || !preg_match('/^[a-z0-9_-]+$/i', $cleanCategory)) {
            throw new \InvalidArgumentException('Недопустимая категория каталога загрузок.');
        }

        $baseReal = realpath(self::getUploadBasePath());
        if ($baseReal === false) {
            throw new \RuntimeException('Каталог загрузок недоступен.');
        }

        $dir = $baseReal . DIRECTORY_SEPARATOR . $cleanCategory;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return $dir . DIRECTORY_SEPARATOR;
    }

    /**
     * Проверяет загруженный файл: ошибка PHP, размер <= maxSize, расширение и реальный MIME (finfo).
     *
     * @param string[] $allowedExtensions
     * @return array{valid: bool, ext?: string, mime?: string, error?: string}
     */
    public static function validateUploadedFile(
        UploadedFile $file,
        array $allowedExtensions,
        int $maxSizeBytes = self::MAX_UPLOAD_SIZE_BYTES
    ): array {
        if ($file->error !== UPLOAD_ERR_OK) {
            return ['valid' => false, 'error' => 'ошибка загрузки файла'];
        }
        if ((int) $file->size <= 0) {
            return ['valid' => false, 'error' => 'пустой файл'];
        }
        if ((int) $file->size > $maxSizeBytes) {
            $maxMb = (int) round($maxSizeBytes / (1024 * 1024));
            return ['valid' => false, 'error' => 'размер файла превышает ' . $maxMb . ' МБ'];
        }

        $ext = strtolower(trim((string) $file->extension));
        $allowedLower = array_map('strtolower', $allowedExtensions);
        if ($ext === '' || !in_array($ext, $allowedLower, true) || !isset(self::MIME_ALLOWLIST_BY_EXTENSION[$ext])) {
            return ['valid' => false, 'error' => 'недопустимый тип файла'];
        }

        if (!is_string($file->tempName) || $file->tempName === '' || !is_file($file->tempName)) {
            return ['valid' => false, 'error' => 'временный файл недоступен'];
        }

        $detectedMime = FileHelper::getMimeType($file->tempName, null, false);
        if ($detectedMime === null || !in_array($detectedMime, self::MIME_ALLOWLIST_BY_EXTENSION[$ext], true)) {
            return ['valid' => false, 'error' => 'содержимое файла не соответствует расширению'];
        }

        return [
            'valid' => true,
            'ext' => $ext,
            'mime' => $detectedMime,
        ];
    }

    public static function generateSafeStorageFilename(string $extension): string
    {
        $ext = strtolower(preg_replace('/[^a-z0-9]/i', '', $extension) ?? '');

        return bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . $ext : '');
    }

    public static function sanitizeOriginalName(string $baseName, string $extension): string
    {
        $cleanBase = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', $baseName));
        if ($cleanBase === '' || $cleanBase === '.' || $cleanBase === '..') {
            $cleanBase = 'file';
        }
        $ext = strtolower(trim($extension));
        $suffix = $ext !== '' ? '.' . $ext : '';
        $maxBaseLen = max(1, 255 - strlen($suffix));

        return mb_substr($cleanBase, 0, $maxBaseLen, 'UTF-8') . $suffix;
    }

    public function getFullPath()
    {
        return self::resolveStoragePath((string) $this->storage_path);
    }

    public function fileExists()
    {
        try {
            return is_file($this->getFullPath());
        } catch (\InvalidArgumentException $e) {
            return false;
        }
    }

    public function getFileSize()
    {
        return $this->fileExists() ? filesize($this->getFullPath()) : $this->size_bytes;
    }

    public function getFormattedFileSize()
    {
        $size = $this->getFileSize();
        if ($size === false) {
            return 'Неизвестно';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }
        return round($size, 2) . ' ' . $units[$i];
    }

    public function getFileIcon()
    {
        $ext = strtolower((string) $this->file_extension);
        $icons = [
            'pdf' => 'fa-file-pdf', 'doc' => 'fa-file-word', 'docx' => 'fa-file-word',
            'xls' => 'fa-file-excel', 'xlsx' => 'fa-file-excel', 'txt' => 'fa-file-alt',
            'jpg' => 'fa-file-image', 'jpeg' => 'fa-file-image', 'png' => 'fa-file-image',
            'gif' => 'fa-file-image', 'bmp' => 'fa-file-image', 'svg' => 'fa-file-image',
        ];
        return $icons[$ext] ?? 'fa-file';
    }

    public function isImageOrScan()
    {
        return in_array(strtolower((string) $this->file_extension), ['pdf', 'png', 'jpeg', 'jpg', 'bmp', 'gif', 'svg'], true);
    }

    public function getPreviewUrl()
    {
        if ($this->isImageOrScan()) {
            return \yii\helpers\Url::to(['tasks/preview', 'id' => $this->id]);
        }
        return \yii\helpers\Url::to(['tasks/download', 'id' => $this->id]);
    }

    public function getDownloadUrl()
    {
        return \yii\helpers\Url::to(['tasks/download', 'id' => $this->id]);
    }

    public function deleteFile()
    {
        try {
            $path = $this->getFullPath();
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        return is_file($path) ? @unlink($path) : true;
    }

    public function afterDelete()
    {
        parent::afterDelete();
        $this->deleteFile();
    }
}
