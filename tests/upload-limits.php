<?php

use App\Helpers\UploadLimits;

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/vendor/autoload.php';

// PHP reads these settings at startup. Exercise both hosting configurations
// regardless of the local CLI's php.ini, without allocating any large files.
if (!isset($argv[1])) {
    foreach (['150M' => '170M', '2M' => '8M'] as $file => $post) {
        $process = proc_open([
            PHP_BINARY, '-d', "upload_max_filesize=$file", '-d', "post_max_size=$post",
            __FILE__, $file,
        ], [1 => STDOUT, 2 => STDERR], $pipes);
        if (!$process || proc_close($process) !== 0) {
            exit(1);
        }
    }
    echo "Upload limit tests passed.\n";
    exit;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

const MB = 1024 * 1024;
$_ENV = [];
$limits = UploadLimits::employeeForm();
if ($argv[1] === '2M') {
    check($limits['post'] === 8 * MB, 'PHP request size ignored.');
    check($limits['employee_file201'] === 2 * MB && $limits['employee_image'] === 2 * MB
        && UploadLimits::defaultBytes() === 2 * MB, 'Lower PHP file size ignored.');
    exit;
}

check($limits['post'] === 170 * MB, 'Wrong total request size.');
foreach (['employee_file201' => 150, 'guarantor_letter' => 150, 'employee_image' => 5] as $field => $mb) {
    $limit = $limits[$field];
    check($limit === $mb * MB, "Wrong default for $field.");
    check(UploadLimits::fileError(['error' => UPLOAD_ERR_OK, 'size' => $limit], $limit) === null,
        "Rejected $field at the limit.");
    check(UploadLimits::fileError(['error' => UPLOAD_ERR_OK, 'size' => $limit + 1], $limit) !== null,
        "Accepted oversized $field.");
}

$_FILES = ['certificate_file' => ['error' => UPLOAD_ERR_OK, 'size' => 10 * MB]];
check(UploadLimits::defaultUploadError() === null, 'Rejected a 10 MB archive attachment.');
$_FILES['other'] = ['error' => UPLOAD_ERR_OK, 'size' => 10 * MB + 1];
check(str_contains(UploadLimits::defaultUploadError() ?? '', '10 MB'), 'Missed the second oversized file.');
$_FILES = ['certificate_file' => ['error' => UPLOAD_ERR_NO_FILE]];
check(UploadLimits::defaultUploadError() === null, 'An edit without a replacement should pass.');
foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_PARTIAL] as $error) {
    $_FILES['certificate_file'] = ['error' => $error, 'size' => 0];
    check(UploadLimits::defaultUploadError() !== null, 'A failed upload was treated as an omitted file.');
}
$_FILES = [];
$_SERVER['CONTENT_LENGTH'] = 170 * MB + 1;
check(str_contains(UploadLimits::defaultUploadError() ?? '', '170 MB'), 'Missed a discarded POST.');
unset($_SERVER['CONTENT_LENGTH']);

$_ENV = ['EMPLOYEE_UPLOAD_MAX_MB' => '80', 'EMPLOYEE_PHOTO_MAX_MB' => '3', 'DEFAULT_UPLOAD_MAX_MB' => '7'];
check(UploadLimits::employeeBytes('employee_file201') === 80 * MB
    && UploadLimits::employeeBytes('guarantor_letter') === 80 * MB
    && UploadLimits::employeeBytes('employee_image') === 3 * MB
    && UploadLimits::defaultBytes() === 7 * MB, 'Custom .env values ignored.');
$_FILES = ['employee_file201' => ['error' => UPLOAD_ERR_OK, 'size' => 7 * MB + 1]];
check(UploadLimits::defaultUploadError() !== null, 'Field name alone must not grant an employee limit.');

foreach (['', '0', '-1', '2.5', 'invalid', '999999999999999999999'] as $invalid) {
    $_ENV['DEFAULT_UPLOAD_MAX_MB'] = $invalid;
    check(UploadLimits::defaultBytes() === 10 * MB, 'Invalid value did not use the default.');
}
