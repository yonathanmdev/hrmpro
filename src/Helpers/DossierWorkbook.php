<?php

namespace App\Helpers;

use RuntimeException;
use App\Models\EmployeeDossier;
use XMLWriter;
use ZipArchive;

/** Native XLSX export. Inline strings preserve identifiers and prevent spreadsheet formulas. */
final class DossierWorkbook
{
    public static function write(string $path, array $sections): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create XLSX.');
        }
        $sheets = $relationships = $overrides = '';
        $index = 0;
        $overflow = [];
        try {
            $indexRows = [];
            foreach ($sections as $name => $rows) {
                $indexRows[] = ['sheet' => $name, 'section' => EmployeeDossier::SECTIONS[$name] ?? $name, 'record_count' => count($rows)];
            }
            $sections = ['index' => $indexRows] + $sections;
            foreach ($sections as $name => $rows) {
                $index++;
                $sheet = self::worksheet($name, $rows, $overflow);
                if (!$zip->addFromString("xl/worksheets/sheet{$index}.xml", $sheet)) {
                    throw new RuntimeException('Cannot write worksheet.');
                }
                self::addSheet($name, $index, $sheets, $relationships, $overrides);
            }
            if ($overflow) {
                $index++;
                $ignored = [];
                $zip->addFromString("xl/worksheets/sheet{$index}.xml", self::worksheet('continuations', $overflow, $ignored));
                self::addSheet('continuations', $index, $sheets, $relationships, $overrides);
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . $overrides . '</Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
                . $sheets . '</sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . $relationships . '<Relationship Id="styles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>');
            $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?>'
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="2"><font><sz val="11"/><name val="Abyssinica SIL"/></font>'
                . '<font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Abyssinica SIL"/></font></fonts>'
                . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FF173450"/><bgColor indexed="64"/></patternFill></fill></fills>'
                . '<borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf></cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
        } finally {
            if (!$zip->close()) {
                throw new RuntimeException('Cannot finish XLSX.');
            }
        }
    }

    private static function addSheet(string $name, int $index, string &$sheets, string &$relationships, string &$overrides): void
    {
        $sheets .= '<sheet name="' . htmlspecialchars($name, ENT_XML1, 'UTF-8') . '" sheetId="' . $index . '" r:id="rId' . $index . '"/>';
        $relationships .= '<Relationship Id="rId' . $index . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $index . '.xml"/>';
        $overrides .= '<Override PartName="/xl/worksheets/sheet' . $index . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }

    private static function worksheet(string $name, array $rows, array &$overflow): string
    {
        $columns = [];
        foreach ($rows as $row) {
            $columns += array_fill_keys(array_keys($row), true);
        }
        $columns = array_keys($columns) ?: ['dossier_employee'];
        if (count($rows) >= 1048576 || count($columns) > 16384) {
            throw new RuntimeException('Excel worksheet limit exceeded.');
        }
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNs(null, 'worksheet', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
        $xml->startElement('cols');
        foreach ($columns as $i => $key) {
            $width = in_array($key, ['remark', 'reason', 'form_details', 'letter_content', 'letter_text', 'old_values', 'new_values'], true) ? 55 : 25;
            $xml->writeRaw('<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $width . '" customWidth="1"/>');
        }
        $xml->endElement();
        $xml->startElement('sheetData');
        $xml->startElement('row');
        $xml->writeAttribute('r', '1');
        foreach ($columns as $i => $key) {
            self::cell($xml, self::column($i + 1) . '1', DossierExport::label($key), true);
        }
        $xml->endElement();
        foreach ($rows as $i => $row) {
            $number = $i + 2;
            $xml->startElement('row');
            $xml->writeAttribute('r', (string) $number);
            foreach ($columns as $j => $key) {
                $value = $row[$key] ?? '';
                $value = is_bool($value) ? ($value ? 'true' : 'false')
                    : (is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                if (mb_strlen($value, 'UTF-8') > 16000) {
                    // Excel limits cell length. Preserve every part on a dedicated worksheet.
                    $parts = mb_str_split($value, 16000, 'UTF-8');
                    foreach ($parts as $part => $text) {
                        $overflow[] = ['sheet' => $name, 'row' => $number, 'field' => $key, 'part' => $part + 1, 'value' => $text];
                    }
                    $value = $parts[0] . ' [continuations: ' . $name . ' #' . $number . ' ' . $key . ']';
                }
                $numeric = in_array($key, ['salary', 'salary_base', 'salary_adjustment', 'amount_change', 'base_salary',
                    'total_salary', 'step_after', 'step_change', 'salary_step', 'days', 'restaamout', 'budget_year',
                    'efficiency_mark', 'amount_suspended', 'file_size', 'used_days', 'remaining_days', 'available_annual_leave_days'], true) && is_numeric($value)
                    && strlen(str_replace(['-', '.'], '', $value)) <= 15;
                self::cell($xml, self::column($j + 1) . $number, $value, false, $numeric);
            }
            $xml->endElement();
        }
        $xml->endElement();
        $xml->writeRaw('<autoFilter ref="A1:' . self::column(count($columns)) . (count($rows) + 1) . '"/>');
        $xml->endElement();
        $xml->endDocument();
        return $xml->outputMemory();
    }

    private static function cell(XMLWriter $xml, string $address, string $value, bool $header, bool $numeric = false): void
    {
        $xml->startElement('c');
        $xml->writeAttribute('r', $address);
        if ($header) {
            $xml->writeAttribute('s', '1');
        } elseif (!$numeric && (mb_strlen($value, 'UTF-8') > 45 || str_contains($value, "\n"))) {
            $xml->writeAttribute('s', '2');
        }
        if ($numeric) {
            $xml->writeElement('v', $value);
        } else {
            $xml->writeAttribute('t', 'inlineStr');
            $xml->startElement('is');
            $xml->startElement('t');
            $xml->writeAttribute('xml:space', 'preserve');
            $xml->text(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '');
            $xml->endElement();
            $xml->endElement();
        }
        $xml->endElement();
    }

    private static function column(int $index): string
    {
        $label = '';
        while ($index > 0) {
            $index--;
            $label = chr(65 + $index % 26) . $label;
            $index = intdiv($index, 26);
        }
        return $label;
    }
}
