<?php

namespace App\Helpers;

final class UploadLimits
{
    private const MB = 1024 * 1024;

    public static function defaultBytes(): int
    {
        return self::fileLimit('DEFAULT_UPLOAD_MAX_MB', 10);
    }

    public static function employeeBytes(string $field): int
    {
        return match ($field) {
            'employee_file201', 'guarantor_letter' => self::fileLimit('EMPLOYEE_UPLOAD_MAX_MB', 150),
            'employee_image' => self::fileLimit('EMPLOYEE_PHOTO_MAX_MB', 5),
            default => self::defaultBytes(),
        };
    }

    public static function employeeForm(): array
    {
        return [
            'post' => self::postBytes(),
            'employee_file201' => self::employeeBytes('employee_file201'),
            'guarantor_letter' => self::employeeBytes('guarantor_letter'),
            'employee_image' => self::employeeBytes('employee_image'),
        ];
    }

    public static function postBytes(): int
    {
        return self::iniBytes('post_max_size');
    }

    private static function fileLimit(string $key, int $fallback): int
    {
        $mb = filter_var($_ENV[$key] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, self::MB)],
        ]);
        $bytes = ($mb ?: $fallback) * self::MB;
        $phpLimit = self::iniBytes('upload_max_filesize');
        $postLimit = self::postBytes();
        return min($bytes, $phpLimit ?: PHP_INT_MAX, $postLimit ?: PHP_INT_MAX);
    }

    private static function iniBytes(string $setting): int
    {
        $value = trim(ini_get($setting));
        if (function_exists('ini_parse_quantity')) {
            return max(0, ini_parse_quantity($value));
        }

        // PHP 8.1 has no ini_parse_quantity().
        return max(0, (int) $value) * match (strtolower(substr($value, -1))) {
            'g' => 1024 ** 3,
            'm' => self::MB,
            'k' => 1024,
            default => 1,
        };
    }

    public static function postError(): ?string
    {
        // PHP discards both $_POST and $_FILES if the entire request is too large.
        $limit = self::postBytes();
        if ($limit > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
            $mb = $limit / self::MB;
            return "የቅጹና የፋይሎቹ አጠቃላይ መጠን ከ{$mb} MB በልጧል። እባክዎ የፋይሎቹን መጠን ይቀንሱና እንደገና ይሞክሩ።";
        }
        return null;
    }

    public static function fileError(array $file, int $limit, string $label = 'ፋይሉ'): ?string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            || ($error === UPLOAD_ERR_OK && ($file['size'] ?? 0) > $limit)) {
            $mb = $limit / self::MB;
            return "{$label} ከ{$mb} MB መብለጥ የለበትም።";
        }
        if ($error !== UPLOAD_ERR_OK || !is_int($file['size'] ?? null)) {
            return "{$label} መጫን አልተቻለም። እባክዎ እንደገና ይሞክሩ።";
        }
        return null;
    }

    public static function defaultUploadError(): ?string
    {
        $error = self::postError();
        if ($error !== null) {
            return $error;
        }
        $limit = self::defaultBytes();
        foreach ($_FILES as $file) {
            $error = self::fileError($file, $limit);
            if ($error !== null) {
                return $error;
            }
        }
        return null;
    }
}
