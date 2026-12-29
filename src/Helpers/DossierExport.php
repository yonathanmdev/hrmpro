<?php

namespace App\Helpers;

use App\Models\Branch;
use App\Models\EmployeeDossier;
use App\Models\EmployeeSeparation;
use App\Models\WarrantyModel;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

/** Build portable employee files and report data using the application's existing letter templates. */
final class DossierExport
{
    private const ROOT = __DIR__ . '/../../';

    public static function label(string $field): string
    {
        return match ($field) {
            'uuid', 'dossier_employee' => 'የሠራተኛ UUID',
            'dossier_employee_name' => 'የሠራተኛ ሙሉ ስም',
            'dossier_employee_code', 'employee_id' => 'የሠራተኛ መለያ',
            'first_name' => 'ስም', 'father_name' => 'የአባት ስም',
            'g_father_name' => 'የአያት ስም', 'mother_name' => 'የእናት ስም',
            'sex' => 'ጾታ', 'birth_date' => 'የትውልድ ቀን (እ.ኤ.አ.)',
            'phone_number' => 'ስልክ', 'yegabcha_huneta' => 'የጋብቻ ሁኔታ',
            'organization_name' => 'ድርጅት', 'branch_name' => 'ቅርንጫፍ',
            'director_name' => 'ዳይሬክቶሬት', 'job_name' => 'የሥራ መደብ',
            'job_identifier_no' => 'የመደብ መለያ', 'dereja' => 'ደረጃ',
            'salary_base' => 'የመደቡ መነሻ ደመወዝ', 'salary_adjustment' => 'የደመወዝ ለውጥ',
            'salary' => 'ጠቅላላ ደመወዝ', 'salary_step' => 'እርከን',
            'date_of_employed' => 'የአሁኑ መደብ መጀመሪያ (እ.ኤ.አ.)',
            'original_hire_date' => 'የመጀመሪያ ቅጥር ቀን (እ.ኤ.አ.)',
            'level_of_education' => 'የትምህርት ደረጃ', 'department' => 'የሰለጠኑበት ሙያ',
            'employment_situation' => 'የቅጥር ሁኔታ', 'pension_number' => 'የጡረታ መለያ ቁጥር',
            'displin_situation' => 'የዲሲፕሊን ሁኔታ', 'competency_situation' => 'የብቃት ሁኔታ',
            'status' => 'ሁኔታ', 'reason' => 'ምክንያት', 'remark' => 'ማስታወሻ',
            'budget_year' => 'በጀት ዓመት', 'restaamout' => 'የተመዘገቡ ቀናት',
            'days' => 'ቀናት', 'amount_change' => 'የገንዘብ ለውጥ', 'step_change' => 'የእርከን ለውጥ',
            'used_days' => 'የተቀነሱ ቀናት', 'remaining_days' => 'ቀሪ ቀናት',
            'available_annual_leave_days' => 'መጠቀም የሚቻል ቀሪ የዓመት ፈቃድ',
            'total_salary' => 'ጠቅላላ ደመወዝ', 'step_after' => 'እርከን',
            'file_name' => 'የፋይል ስም', 'file_kind' => 'የፋይል አይነት',
            'available' => 'የፋይል ሁኔታ', 'archive_path' => 'በZIP ውስጥ ያለበት ቦታ',
            'letter_title' => 'የደብዳቤ ርዕስ', 'letter_text' => 'የደብዳቤ ሙሉ ጽሑፍ',
            default => str_ends_with($field, '_eth')
                ? str_replace(' (እ.ኤ.አ.)', '', self::label(substr($field, 0, -4))) . ' ዓ.ም.'
                : str_replace('_', ' ', $field),
        };
    }

    public static function name(array $employee): string
    {
        return trim(implode(' ', [$employee['first_name'] ?? '', $employee['father_name'] ?? '', $employee['g_father_name'] ?? '']));
    }

    public static function employeeFolder(string $uuid): string
    {
        return 'employees/' . rawurlencode($uuid);
    }

    /** Prepare the same data, file manifest and letter index for XLSX, PDF/print and ZIP. */
    public static function prepare(array $sections): array
    {
        $employees = array_column($sections['employees'], null, 'uuid');
        $sections['files'] = self::files($sections);
        $sections['letters'] = self::letters($sections);
        foreach ($sections as $section => &$rows) {
            foreach ($rows as &$row) {
                $employee = $employees[$row['dossier_employee'] ?? $row['uuid'] ?? ''] ?? null;
                if ($employee) {
                    $row = [
                        'dossier_employee' => $employee['uuid'],
                        'dossier_employee_name' => self::name($employee),
                        'dossier_employee_code' => $employee['employee_id'],
                    ] + $row;
                }
                // Keep the original Gregorian values and add Ethiopian dates for human-readable exports.
                foreach (array_keys($row) as $key) {
                    if (is_string($row[$key]) && preg_match('/^\d{4}-\d{2}-\d{2}(?: |$)/', $row[$key])
                        && preg_match('/(?:date|_at$)/', $key)) {
                        $date = WarrantyLetter::date($row[$key]);
                        if ($date !== '') {
                            $row[$key . '_eth'] = $date;
                        }
                    }
                }
            }
            unset($row);
        }
        unset($rows);
        return $sections;
    }

    public static function groupByEmployee(array $sections): array
    {
        $groups = [];
        foreach ($sections['employees'] as $employee) {
            $groups[$employee['uuid']] = array_fill_keys(array_keys($sections), []);
        }
        foreach ($sections as $section => $rows) {
            foreach ($rows as $row) {
                $uuid = $row['dossier_employee'] ?? $row['uuid'] ?? '';
                if (isset($groups[$uuid])) {
                    $groups[$uuid][$section][] = $row;
                }
            }
        }
        return $groups;
    }

    /** Include the actual generated wording in the combined Excel and PDF/print dossier. */
    public static function includeLetterText(array $sections, PDO $db): array
    {
        $letterhead = self::letterhead($sections, $db);
        $groups = self::groupByEmployee($sections);
        $employees = array_column($sections['employees'], null, 'uuid');
        foreach ($sections['letters'] as &$letter) {
            $uuid = $letter['dossier_employee'];
            try {
                $html = self::renderLetter($letter, $employees[$uuid], $groups[$uuid], $db, $letterhead);
                $letter['letter_text'] = self::letterText($html, $letter['letter_kind']);
            } catch (Throwable $error) {
                error_log('HRM dossier letter text: ' . $error->getMessage());
                $letter['available'] = 'missing';
            }
        }
        unset($letter);
        return $sections;
    }

    private static function files(array $sections): array
    {
        $files = $paths = [];
        $add = static function (string $employee, string $kind, string $id, mixed $file, array $folders) use (&$files, &$paths): void {
            if (!is_string($file) || trim($file) === '') {
                return;
            }
            $path = self::resolveFile($file, $folders);
            $token = hash('sha256', $employee . '|' . $kind . '|' . $id . '|' . $file);
            $safeName = preg_replace('/[^\p{L}\p{N}._ -]/u', '_', basename(str_replace('\\', '/', $file))) ?: 'attachment';
            // Multiple audit events may reference the same physical file. Keep all
            // references but store the bytes only once per employee in the ZIP.
            $archivePath = self::employeeFolder($employee) . '/files/' . $kind . '/' . substr($token, 0, 16) . '-' . mb_substr($safeName, 0, 150);
            if ($path !== null) {
                $archivePath = $paths[$employee . '|' . $path] ??= $archivePath;
            }
            $files[$token] = [
                'dossier_employee' => $employee, 'file_kind' => $kind, 'record_id' => $id,
                'file_name' => $file, 'available' => $path ? 'available' : 'missing',
                'archive_path' => $archivePath,
                'token' => $token, 'folders' => $folders,
            ];
        };
        foreach ($sections['employees'] as $row) {
            $add($row['uuid'], 'photo', $row['uuid'], $row['employee_image'], ['images']);
            $add($row['uuid'], 'profile', $row['uuid'], $row['employee_file201'], ['documents']);
        }
        foreach (['guarantors' => ['guarantor', 'guarantor_letter', ['documents']],
            'documents' => ['document', 'file_url', ['documents']],
            'plans' => ['bsc', 'file_path', ['documents']],
            'evaluations' => ['evaluation', 'file_path', ['documents', 'efficiency']]] as $section => [$kind, $field, $folders]) {
            foreach ($sections[$section] as $row) {
                $add($row['dossier_employee'], $kind, $row['id'], $row[$field], $folders);
            }
        }
        // File replacements may still have an older copy on disk. Include references
        // recorded in the employee's own audit history, while reporting missing files.
        foreach ($sections['audit'] as $row) {
            foreach (['old_values', 'new_values'] as $field) {
                $values = json_decode($row[$field] ?? '', true);
                if (!is_array($values)) {
                    continue;
                }
                array_walk_recursive($values, static function ($value, $key) use ($row, $add): void {
                    $folders = match ($key) {
                        'employee_image' => ['images'],
                        'employee_file201', 'guarantor_letter', 'file_url', 'file_path' => ['documents', 'efficiency'],
                        'file' => match ($row['action']) {
                            'employee_image_replaced' => ['images'],
                            'employee_file201_replaced' => ['documents'],
                            default => [],
                        },
                        default => [],
                    };
                    // Audit messages sometimes contain a description in place of a filename.
                    if ($folders && is_string($value) && preg_match('/\.[A-Za-z0-9]{1,10}\z/', $value)) {
                        $add($row['dossier_employee'], 'historical', (string) $row['pid'], $value, $folders);
                    }
                });
            }
        }
        return array_values($files);
    }

    /** Resolve only a recorded basename under known upload folders, including symlink checks. */
    public static function resolveFile(string $file, array $folders): ?string
    {
        if (basename(str_replace('\\', '/', $file)) !== $file || in_array($file, ['.', '..'], true) || str_contains($file, "\0")) {
            return null;
        }
        $root = realpath(self::ROOT . 'storage/uploads');
        if (!$root) {
            return null;
        }
        foreach ($folders as $folder) {
            if (!in_array($folder, ['images', 'documents', 'efficiency'], true)) {
                continue;
            }
            $directory = realpath($root . DIRECTORY_SEPARATOR . $folder);
            $path = $directory && dirname($directory) === $root
                ? realpath($directory . DIRECTORY_SEPARATOR . $file) : false;
            if ($path && dirname($path) === $directory && is_file($path) && is_readable($path)) {
                return $path;
            }
        }
        return null;
    }

    private static function letters(array $sections): array
    {
        $letters = [];
        $add = static function (string $uuid, string $kind, string $id, string $title) use (&$letters): void {
            $letters[] = ['dossier_employee' => $uuid, 'letter_kind' => $kind, 'record_id' => $id,
                'letter_title' => $title,
                'route' => 'employee-dossier-letter/' . rawurlencode($uuid) . '/' . rawurlencode($id) . '?kind=' . rawurlencode($kind),
                'available' => 'available',
                'archive_path' => self::employeeFolder($uuid) . '/letters/' . $kind . '-' . rawurlencode($id) . '.html'];
        };
        foreach ($sections['employees'] as $employee) {
            if (!empty($employee['date_of_employed']) && in_array((int) $employee['is_deleted'], [0, 3], true)
                && ($employee['status'] !== 'Onboarding' || !empty($employee['separation_id']))) {
                $add($employee['uuid'], 'experience', $employee['uuid'], 'የሥራ ልምድ ደብዳቤ');
            }
        }
        foreach ($sections['benefits'] as $row) {
            $add($row['dossier_employee'], 'benefit', $row['id'], EmployeeBenefitsLetter::content($row)['subject']);
        }
        foreach ($sections['separations'] as $row) {
            $add($row['dossier_employee'], 'separation', $row['id'], 'የመልቀቂያ / የመደብ ሽግግር ቅጽ');
        }
        foreach ($sections['warranties'] as $row) {
            if ((int) $row['is_deleted'] === 0) {
                $add($row['dossier_employee'], 'warranty', $row['id'], 'የዋስትና ደብዳቤ');
            }
        }
        return $letters;
    }

    /** Produce an archive with the original attachments, native workbook and portable HTML letters. */
    public static function archive(string $path, array $sections, PDO $db): void
    {
        $excel = tempnam(sys_get_temp_dir(), 'hrm-dossier-xlsx-');
        if ($excel === false) {
            throw new RuntimeException('Cannot create workbook.');
        }
        $zip = new ZipArchive();
        $opened = false;
        try {
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot create ZIP.');
            }
            $opened = true;
            $missing = [];
            $addedPaths = [];
            // Recheck immediately before adding a file in case an upload was replaced.
            foreach ($sections['files'] as &$file) {
                $source = self::resolveFile($file['file_name'], $file['folders']);
                if (isset($addedPaths[$file['archive_path']])) {
                    continue;
                }
                if (!$source || !$zip->addFile($source, $file['archive_path'])) {
                    $file['available'] = 'missing';
                    $missing[] = $file['file_name'] . ' (' . $file['dossier_employee_code'] . ')';
                } else {
                    $addedPaths[$file['archive_path']] = true;
                }
            }
            unset($file);

            $assets = [
                'public/fonts/abyssinica-sil/AbyssinicaSIL-Regular.ttf',
                'public/plugins/fontawesome-free/css/all.min.css',
                'public/plugins/fontawesome-free/webfonts/fa-solid-900.woff2',
                'public/plugins/fontawesome-free/webfonts/fa-regular-400.woff2',
                'public/js/letter-reference.js',
                'public/js/employee-experience-letter.js',
                'public/js/employee-benefits-letter.js',
                'public/js/employee-warranty-letter.js',
                'public/js/employee-dossier-print.js',
                'public/css/letter-header.css',
            ];
            $letterhead = self::letterhead($sections, $db);
            $regional = ($letterhead['letter_header_style'] ?? '') === 'regional';
            if ($regional) {
                $assets[] = 'public/images/region-logo.png';
            }
            foreach ($assets as $asset) {
                if (is_file(self::ROOT . $asset)) {
                    $zip->addFile(self::ROOT . $asset, $asset);
                }
            }
            $logo = $letterhead['logo_url'] ?? $_SESSION['user']['logo_url'] ?? '';
            $logoPath = is_string($logo) ? self::resolveFile($logo, ['images']) : null;
            if ($logoPath) {
                $zip->addFile($logoPath, 'public/images/institution-logo-' . basename($logoPath));
            }
            $groups = self::groupByEmployee($sections);
            foreach ($sections['employees'] as $employee) {
                $personal = $groups[$employee['uuid']];
                foreach ($personal['letters'] as $letter) {
                    $letterText = null;
                    try {
                        $html = self::renderLetter($letter, $employee, $personal, $db, $letterhead, true, $logoPath);
                        if (!$zip->addFromString($letter['archive_path'], $html)) {
                            throw new RuntimeException('Cannot add letter.');
                        }
                        $letterText = self::letterText($html, $letter['letter_kind']);
                    } catch (Throwable $error) {
                        // Preserve the source records and explicitly report any letter that cannot be generated.
                        error_log('HRM dossier letter generation failed: ' . $error->getMessage());
                        $missing[] = $letter['letter_title'] . ' (' . $letter['dossier_employee_code'] . ')';
                        foreach ($sections['letters'] as &$entry) {
                            if ($entry['archive_path'] === $letter['archive_path']) {
                                $entry['available'] = 'missing';
                            }
                        }
                        unset($entry);
                        foreach ($personal['letters'] as &$entry) {
                            if ($entry['archive_path'] === $letter['archive_path']) {
                                $entry['available'] = 'missing';
                            }
                        }
                        unset($entry);
                    }
                    if ($letterText !== null) {
                        foreach ($sections['letters'] as &$entry) {
                            if ($entry['archive_path'] === $letter['archive_path']) {
                                $entry['letter_text'] = $letterText;
                            }
                        }
                        unset($entry);
                        foreach ($personal['letters'] as &$entry) {
                            if ($entry['archive_path'] === $letter['archive_path']) {
                                $entry['letter_text'] = $letterText;
                            }
                        }
                        unset($entry);
                    }
                }
                $json = json_encode($personal, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (!$zip->addFromString(self::employeeFolder($employee['uuid']) . '/record.json', $json)) {
                    throw new RuntimeException('Cannot add employee record.');
                }
            }
            DossierWorkbook::write($excel, $sections);
            if (!$zip->addFile($excel, 'employee-records.xlsx')
                || !$zip->addFromString('employee-dossier.html', self::printable($sections, true))) {
                throw new RuntimeException('Cannot add dossier index or workbook.');
            }
            if (!$zip->addFromString('README.txt', "የሙሉ ማህደር መክፈቻ: employee-dossier.html\n" .
                "የExcel ሰነድ: employee-records.xlsx\n\nEmployee records: " . count($sections['employees']) .
                "\nOpen employee-dossier.html to read the complete dossier and print/save as PDF.\n"
                . "employee-records.xlsx contains the selected employees and separate sheets for their histories.\n"
                . "Each employees/<uuid> folder contains record.json, original attachments and available printable letters.\n"
                . ($missing ? "\nUnavailable files or letters (source records retained):\n" . implode("\n", array_unique($missing)) : "\nAll referenced files and letters were included."))) {
                throw new RuntimeException('Cannot add archive instructions.');
            }
            $closed = $zip->close();
            $opened = false;
            if (!$closed) {
                throw new RuntimeException('Cannot finalize ZIP.');
            }
        } finally {
            if ($opened) {
                $zip->close();
            }
            if (is_file($excel)) {
                unlink($excel);
            }
        }
    }

    public static function printable(array $sections, bool $offline = false): string
    {
        return self::render('employee-dossier-print', compact('sections', 'offline'));
    }

    public static function letter(array $sections, string $kind, string $id, PDO $db): ?string
    {
        if (count($sections['employees']) !== 1) {
            return null;
        }
        foreach ($sections['letters'] as $letter) {
            if ($letter['letter_kind'] === $kind && $letter['record_id'] === $id) {
                return self::renderLetter($letter, $sections['employees'][0], $sections, $db, self::letterhead($sections, $db));
            }
        }
        return null;
    }

    /** Read printable content from the existing letter template, without its controls or scripts. */
    private static function letterText(string $html, string $kind): string
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $selector = match ($kind) {
                'benefit' => '//*[@id="benefit-letter-paper"]',
                'experience' => '//*[contains(concat(" ", normalize-space(@class), " "), " page-wrap ")]',
                'warranty' => '//*[contains(concat(" ", normalize-space(@class), " "), " warranty-paper ")]',
                'separation' => '//main',
                default => '//body',
            };
            $node = $xpath->query($selector)?->item(0);
            if (!$node) {
                throw new RuntimeException('Printable letter content unavailable.');
            }
            return trim(preg_replace('/\n{3,}/', "\n\n", self::nodeText($node)) ?? '');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function nodeText(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return preg_replace('/\s+/u', ' ', $node->nodeValue ?? '') ?? '';
        }
        $tag = strtolower($node->nodeName);
        if (in_array($tag, ['script', 'style', 'button', 'nav', 'input'], true)) {
            return '';
        }
        if ($tag === 'br') {
            return "\n";
        }
        if ($tag === 'img' && $node instanceof DOMElement) {
            return $node->getAttribute('alt') . "\n";
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= self::nodeText($child);
        }
        if (in_array($tag, ['td', 'th'], true)) {
            return trim($text) . ' | ';
        }
        if (in_array($tag, ['p', 'div', 'tr', 'h1', 'h2', 'h3', 'h4', 'header', 'footer', 'section', 'article', 'li'], true)) {
            return trim($text) === '' ? '' : "\n" . trim($text) . "\n";
        }
        return $text;
    }

    // EmployeeDossier snapshots are scoped to a single organization and branch.
    private static function letterhead(array $sections, PDO $db): array
    {
        $employee = $sections['employees'][0] ?? null;
        return $employee ? (new Branch($db))->letterhead($employee['organization_id'], $employee['branch_id']) : [];
    }

    private static function renderLetter(array $letter, array $employee, array $personal, PDO $db, array $letterhead, bool $offline = false, ?string $logoPath = null): string
    {
        $base = $_ENV['BASE_URL'];
        $session = $_SESSION;
        if ($offline) {
            $_ENV['BASE_URL'] = '../../..';
        }
        // Offline benefit letters may be printed, but have no server save controls.
        unset($_SESSION['success'], $_SESSION['error']);
        if ($offline && !$logoPath) {
            $_SESSION['user']['logo_url'] = '';
            $letterhead['logo_url'] = '';
        }
        try {
            $organization = $employee['organization_id'];
            $branch = $employee['branch_id'];
            $id = $letter['record_id'];
            $html = match ($letter['letter_kind']) {
                'experience' => self::experienceLetter($employee, $personal, $letterhead),
                'benefit' => self::render('employee-benefits-letter', [
                    'letterhead' => $letterhead,
                    'record' => array_column($personal['benefits'], null, 'id')[$id] + [
                        'branch_name' => $employee['branch_name'], 'organization_name' => $employee['organization_name'],
                    ],
                ]),
                'separation' => self::separationLetter(array_column($personal['separations'], null, 'id')[$id], $letterhead),
                'warranty' => self::render('employee-warranty-letter', [
                    'letterhead' => $letterhead,
                    'employee' => $employee,
                    'warranty' => (new WarrantyModel($db))->getWarrantyDetails($id, $organization, $branch, $employee['uuid'], true)
                        ?: throw new RuntimeException('Warranty letter unavailable.'),
                ]),
                default => throw new RuntimeException('Unknown letter.'),
            };
            if ($logoPath) {
                $html = preg_replace('~\.\./\.\./\.\./serve-file\?[^"\']+~', '../../../public/images/institution-logo-' . rawurlencode(basename($logoPath)), $html) ?? $html;
            }
            // Archived copies link back to the offline dossier, rather than to application actions.
            if ($offline) {
                $html = preg_replace('~href="\.\./\.\./\.\./employee-[^"]*"~', 'href="../../../employee-dossier.html"', $html) ?? $html;
            }
            return $html;
        } finally {
            $_ENV['BASE_URL'] = $base;
            $_SESSION = $session;
        }
    }

    private static function separationLetter(array $record, array $letterhead): string
    {
        $record['form_details'] = json_decode($record['form_details'] ?? '', true) ?: [];
        return self::render('employee-separation-print', [
            'letterhead' => $letterhead,
            'record' => $record, 'reasons' => EmployeeSeparation::REASONS, 'statuses' => EmployeeSeparation::STATUSES,
            'formatDate' => static fn (?string $value): string => WarrantyLetter::date($value) ?: '—',
        ]);
    }

    private static function experienceLetter(array $employee, array $personal, array $letterhead): string
    {
        // Use the same effective record selection and template as the online experience letter.
        $experiences = array_values(array_filter($personal['experiences'], static fn (array $row): bool => (int) $row['is_deleted'] === 0));
        usort($experiences, static fn (array $a, array $b): int => $b['start_date'] <=> $a['start_date']);
        $studyLeaves = array_map(static fn (array $row): array => ['start_date' => $row['agreement_date'], 'end_date' => $row['end_date']],
            array_values(array_filter($personal['scholarships'], static fn (array $row): bool => (int) $row['is_deleted'] === 0)));
        return self::render('employee-experience-letter', [
            'letterhead' => $letterhead,
            'employee' => $employee, 'experiences' => $experiences, 'studyLeaves' => $studyLeaves,
            'positionPeriod' => EmployeeSeparation::positionPeriodFromHistory($personal['separations'], (string) $employee['job_property_id']),
            'isPrint' => true,
        ]);
    }

    private static function render(string $view, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            require self::ROOT . 'views/' . $view . '.php';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
