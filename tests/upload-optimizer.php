<?php
// Regression checks for lossless upload optimization and safe fallback using temporary test files; run with PHP CLI.

use App\Helpers\UploadOptimizer;

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function samplePdf(string $extra = ''): string
{
    $content = str_repeat("10 10 20 20 re S\n", 3000);
    $objects = [
        "<< /Type /Catalog /Pages 2 0 R $extra >>",
        '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources <<>> /Contents 4 0 R >>',
        '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream',
    ];
    $pdf = "%PDF-1.5\n";
    $xref = "xref\n0 5\n0000000000 65535 f \n";
    foreach ($objects as $index => $object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($index + 1) . " 0 obj\n$object\nendobj\n";
    }
    return $pdf . $xref . "trailer\n<< /Root 1 0 R /Size 5 >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
}

$dir = sys_get_temp_dir() . '/hrm-optimizer-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
    $path = "$dir/test.pdf";
    $source = samplePdf();
    file_put_contents($path, $source);
    UploadOptimizer::optimize($path, 'application/pdf');
    $enabled = function_exists('proc_open') && function_exists('proc_close');
    if ($enabled) {
        check(filesize($path) < strlen($source), 'Expected a smaller PDF. Check qpdf and server tools.');
        check(mime_content_type($path) === 'application/pdf', 'Lost PDF format');
    } else {
        check(file_get_contents($path) === $source, 'Disabled tools must preserve original bytes');
    }

    foreach ([
        'signature marker' => samplePdf('/ByteRange [0 100 150 200]'),
        'interactive form' => samplePdf('/AcroForm << /Fields [] >>'),
        'invalid PDF' => "%PDF-1.6\ntruncated",
    ] as $case => $original) {
        file_put_contents($path, $original);
        UploadOptimizer::optimize($path, 'application/pdf');
        check(file_get_contents($path) === $original, "Unexpected change to $case");
    }

    $image = imagecreatetruecolor(800, 400);
    imagefill($image, 0, 0, 0xffffff);
    for ($y = 0; $y < 400; $y += 20) {
        imagestring($image, 5, 20, $y, 'Certificate of employment 0123456789', 0x101010);
    }
    imagejpeg($image, "$dir/test.jpg", 95);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefilledrectangle($image, 500, 0, 799, 399, imagecolorallocatealpha($image, 10, 20, 30, 64));
    imagepng($image, "$dir/test.png", 0);

    foreach (['jpg' => 'image/jpeg', 'png' => 'image/png'] as $extension => $mime) {
        $path = "$dir/test.$extension";
        $original = file_get_contents($path);
        UploadOptimizer::optimize($path, $mime);
        $result = file_get_contents($path);
        if (!$enabled) {
            check($original === $result, "Changed $extension with tools disabled");
            continue;
        }
        check(strlen($result) < strlen($original), "Expected a smaller $extension. Check server tools.");
        check(mime_content_type($path) === $mime, "Lost $extension format");
        $before = imagecreatefromstring($original);
        $after = imagecreatefromstring($result);
        check(imagesx($after) === 800 && imagesy($after) === 400, 'Image dimensions changed');
        for ($y = 0; $y < 400; $y++) {
            for ($x = 0; $x < 800; $x++) {
                if (imagecolorat($before, $x, $y) !== imagecolorat($after, $x, $y)) {
                    throw new RuntimeException("Pixel changed in $extension at ($x, $y)");
                }
            }
        }
        UploadOptimizer::optimize($path, $mime);
        check(file_get_contents($path) === $result, 'An already optimized image was rewritten');
    }
    check(!glob("$dir/.opt-*"), 'Temporary files left behind');
    echo $enabled ? "Lossless upload tests passed.\n" : "Original-file fallback tests passed.\n";
} finally {
    foreach (array_merge(glob("$dir/test.*"), glob("$dir/.opt-*")) as $path) {
        unlink($path);
    }
    rmdir($dir);
}
