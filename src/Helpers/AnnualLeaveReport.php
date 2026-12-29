<?php
// Annual leave print HTML, PDF and Word generation from EmployeeOnleaveController report records. Modify layout/export formatting here.

namespace App\Helpers;

use RuntimeException;
use ZipArchive;

final class AnnualLeaveReport
{
    private const FONT = 'Abyssinica SIL';
    private const FONT_PATH = '/public/fonts/abyssinica-sil/AbyssinicaSIL-Regular.ttf';
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const OFFICE_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const EMPTY_MESSAGE = 'የተመዘገበ ፈቃድ የለም።';

    private const COLUMNS = [
        'employee_name' => ['የሠራተኛ ስም', 14],
        'employee_code' => ['መለያ ቁጥር', 8],
        'start_date' => ['የመውጫ ቀን', 9],
        'return_date' => ['የመመለሻ ቀን', 9],
        'returned_date' => ['የተመለሰበት', 9],
        'days_used' => ['ቀናት', 5],
        'allocations' => ['የተቀነሰበት በጀት ዓመት', 17],
        'registered_by_name' => ['መዝጋቢ', 10],
        'returned_by_name' => ['መመለሱን የመዘገበ', 9],
        'status_label' => ['ሁኔታ', 10],
    ];

    // Return the standalone printable annual leave HTML.
    public static function printable(array $records, string $title, string $branchName, string $filterLabel = ''): string
    {
        return self::html($records, $title, $branchName, $filterLabel, false);
    }

    // Select the requested PDF or Word download format and generate the report.
    public static function download(string $format, array $records, string $title, string $branchName, string $filterLabel = ''): void
    {
        if ($format === 'pdf') {
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
            echo self::html($records, $title, $branchName, $filterLabel, true);
            return;
        }
        if ($format !== 'docx') {
            throw new RuntimeException('Unsupported annual leave report format.');
        }

        $path = tempnam(sys_get_temp_dir(), 'hrm-docx-');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary Word report.');
        }
        try {
            self::writeWord($path, $records, $title, $branchName, $filterLabel);
            $size = filesize($path);
            if ($size === false || $size === 0) {
                throw new RuntimeException('The Word report is empty.');
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
            header('Content-Disposition: attachment; filename="annual-leave-history.docx"');
            header('Content-Length: ' . $size);
            header('Cache-Control: no-store');
            readfile($path);
        } finally {
            unlink($path);
        }
    }

    private static function html(array $records, string $title, string $branchName, string $filterLabel, bool $downloadPdf): string
    {
        $columns = self::COLUMNS;
        $emptyMessage = self::EMPTY_MESSAGE;
        $baseUrl = rtrim($_ENV['BASE_URL'] ?? '', '/');
        $fontUrl = $baseUrl . self::FONT_PATH;
        $nonce = $GLOBALS['nonce'] ?? '';
        $escape = static fn ($text): string => htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $recordText = static fn ($text): string => self::recordText($text);

        ob_start();
        try {
            require dirname(__DIR__, 2) . '/views/employee-leave-report.php';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    // Compose the Word document archive and relationship files.
    private static function writeWord(string $path, array $records, string $title, string $branchName, string $filterLabel): void
    {
        $font = file_get_contents(dirname(__DIR__, 2) . self::FONT_PATH);
        if ($font === false || strlen($font) < 32) {
            throw new RuntimeException('The Ethiopic report font is unavailable.');
        }
        // WordprocessingML obfuscates the first 32 bytes with the reversed font-key bytes.
        $fontKey = '{31F48011-757A-4BC8-A685-848053215DE0}';
        $keyBytes = strrev(hex2bin(str_replace(['{', '}', '-'], '', $fontKey)));
        $font = (substr($font, 0, 32) ^ ($keyBytes . $keyBytes)) . substr($font, 32);

        $wordNs = self::WORD_NS;
        $officeRel = self::OFFICE_REL;
        $fontName = self::FONT;
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $parts = [
            '[Content_Types].xml' => $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Default Extension="odttf" ContentType="application/vnd.openxmlformats-officedocument.obfuscatedFont"/>'
                . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
                . '<Override PartName="/word/fontTable.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.fontTable+xml"/>'
                . '<Override PartName="/word/footer.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/></Types>',
            '_rels/.rels' => self::wordRelationships(['officeDocument' => 'word/document.xml']),
            'word/_rels/document.xml.rels' => self::wordRelationships([
                'styles' => 'styles.xml', 'fontTable' => 'fontTable.xml', 'footer' => 'footer.xml',
            ]),
            'word/_rels/fontTable.xml.rels' => self::wordRelationships(['font' => 'fonts/abyssinica-sil.odttf']),
            'word/document.xml' => $xml . self::wordDocument($records, $title, $branchName, $filterLabel),
            'word/styles.xml' => $xml . "<w:styles xmlns:w=\"$wordNs\"><w:docDefaults><w:rPrDefault><w:rPr>"
                . "<w:rFonts w:ascii=\"$fontName\" w:hAnsi=\"$fontName\" w:eastAsia=\"$fontName\" w:cs=\"$fontName\"/>"
                . '<w:sz w:val="18"/><w:szCs w:val="18"/></w:rPr></w:rPrDefault>'
                . '<w:pPrDefault><w:pPr><w:spacing w:after="50"/></w:pPr></w:pPrDefault></w:docDefaults></w:styles>',
            'word/fontTable.xml' => $xml . "<w:fonts xmlns:w=\"$wordNs\" xmlns:r=\"$officeRel\">"
                . "<w:font w:name=\"$fontName\"><w:embedRegular r:id=\"rId-font\" w:fontKey=\"$fontKey\"/></w:font></w:fonts>",
            'word/footer.xml' => $xml . "<w:ftr xmlns:w=\"$wordNs\"><w:p><w:pPr><w:jc w:val=\"right\"/></w:pPr>"
                . '<w:fldSimple w:instr="PAGE"><w:r><w:t>1</w:t></w:r></w:fldSimple></w:p></w:ftr>',
            'word/fonts/abyssinica-sil.odttf' => $font,
        ];

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Word report package.');
        }
        try {
            foreach ($parts as $name => $content) {
                if (!$zip->addFromString($name, $content)) {
                    throw new RuntimeException('Could not write the Word report package.');
                }
            }
        } finally {
            if (!$zip->close()) {
                throw new RuntimeException('Could not finalize the Word report.');
            }
        }
    }

    private static function wordDocument(array $records, string $title, string $branchName, string $filterLabel): string
    {
        $wordNs = self::WORD_NS;
        $officeRel = self::OFFICE_REL;
        $document = "<w:document xmlns:w=\"$wordNs\" xmlns:r=\"$officeRel\"><w:body>";
        $document .= self::wordParagraph($title, 34);
        foreach ([$branchName, $filterLabel] as $context) {
            if ($context !== '') {
                $document .= self::wordParagraph($context, 22);
            }
        }

        if (!$records) {
            $document .= self::wordParagraph(self::EMPTY_MESSAGE);
        } else {
            $document .= '<w:tbl><w:tblPr><w:tblW w:w="15000" w:type="dxa"/><w:tblBorders>';
            foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $edge) {
                $document .= "<w:$edge w:val=\"single\" w:sz=\"5\" w:color=\"A9B9C9\"/>";
            }
            $document .= '</w:tblBorders><w:tblLayout w:type="fixed"/><w:tblCellMar>'
                . '<w:top w:w="55" w:type="dxa"/><w:left w:w="75" w:type="dxa"/>'
                . '<w:bottom w:w="55" w:type="dxa"/><w:right w:w="75" w:type="dxa"/>'
                . '</w:tblCellMar></w:tblPr><w:tblGrid>';
            foreach (self::COLUMNS as [, $width]) {
                $document .= '<w:gridCol w:w="' . ($width * 150) . '"/>';
            }
            $document .= '</w:tblGrid><w:tr><w:trPr><w:cantSplit/><w:tblHeader/></w:trPr>';
            foreach (self::COLUMNS as [$label, $width]) {
                $document .= self::wordCell($label, $width, true);
            }
            $document .= '</w:tr>';
            foreach ($records as $record) {
                $document .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
                foreach (self::COLUMNS as $field => [, $width]) {
                    $document .= self::wordCell(self::recordText($record[$field] ?? null), $width);
                }
                $document .= '</w:tr>';
            }
            $document .= '</w:tbl>';
        }

        return $document . '<w:sectPr><w:footerReference w:type="default" r:id="rId-footer"/>'
            . '<w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/>'
            . '<w:pgMar w:top="650" w:right="650" w:bottom="650" w:left="650" w:header="300" w:footer="300" w:gutter="0"/>'
            . '</w:sectPr></w:body></w:document>';
    }

    private static function wordRelationships(array $targets): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="' . self::PACKAGE_REL . '">';
        foreach ($targets as $type => $target) {
            $xml .= '<Relationship Id="rId-' . $type . '" Type="' . self::OFFICE_REL . '/' . $type . '" Target="' . $target . '"/>';
        }
        return $xml . '</Relationships>';
    }

    private static function wordCell(string $text, int $width, bool $heading = false): string
    {
        return '<w:tc><w:tcPr><w:tcW w:w="' . ($width * 150) . '" w:type="dxa"/>'
            . ($heading ? '<w:shd w:val="clear" w:fill="E7EFF6"/>' : '')
            . '</w:tcPr>' . self::wordParagraph($text) . '</w:tc>';
    }

    private static function wordParagraph(string $text, int $size = 18): string
    {
        $safe = htmlspecialchars($text, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
        return '<w:p><w:r><w:rPr><w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/></w:rPr>'
            . '<w:t xml:space="preserve">' . $safe . '</w:t></w:r></w:p>';
    }

    private static function recordText(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));
        return $text === '' ? '—' : $text;
    }
}
