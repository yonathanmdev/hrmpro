<?php
// Optimize supported newly uploaded documents/images while preserving content; FileUploadTrait invokes it and tests/upload-optimizer.php checks fallback behavior.

namespace App\Helpers;

/** Lossless, best-effort optimization of a newly stored upload. */
final class UploadOptimizer
{
    // Select the optimizer based on the uploaded file type and preserve a valid original when optimization is unsuitable.
    public static function optimize(string $path, string $mime): void
    {
        if (!function_exists('proc_open') || !function_exists('proc_close')
            || !@is_executable('/usr/bin/timeout') || !@is_executable('/usr/bin/prlimit')) {
            return;
        }

        $size = filesize($path);
        if (!$size) {
            return;
        }

        // Keep the source intact until a smaller result can replace it atomically.
        // OptiPNG creates backup files if its output path already exists.
        $candidate = dirname($path) . '/.opt-' . bin2hex(random_bytes(16));

        try {
            $ok = match ($mime) {
                'application/pdf' => self::optimizePdf($path, $candidate),
                'image/jpeg' => self::run([
                    'jpegtran', '-strict', '-copy', 'all', '-optimize', '-outfile', $candidate, $path,
                ]) !== null,
                'image/png' => self::run([
                    'optipng', '-quiet', '-nx', '-o2', '-out', $candidate, $path,
                ]) !== null,
                default => false,
            };

            clearstatcache(true, $candidate);
            $newSize = $ok && is_file($candidate) ? filesize($candidate) : 0;
            if (!$newSize || $newSize >= $size || mime_content_type($candidate) !== $mime) {
                return;
            }

            if ($mime !== 'application/pdf') {
                $before = @getimagesize($path);
                $after = @getimagesize($candidate);
                if (!$before || !$after || $before[0] !== $after[0] || $before[1] !== $after[1]) {
                    return;
                }
            }

            if (!chmod($candidate, fileperms($path) & 0666) || !rename($candidate, $path)) {
                error_log('Could not replace upload with optimized copy. Original retained.');
            }
        } finally {
            if (is_file($candidate)) {
                unlink($candidate);
            }
        }
    }

    // Use the configured PDF optimization tool with format and safety checks.
    private static function optimizePdf(string $path, string $candidate): bool
    {
        // Rewriting a signature invalidates it. Leave protected and interactive PDFs alone.
        $info = self::run(['qpdf', '--json', '--json-key=acroform', '--json-key=encrypt', $path]);
        $pdf = json_decode($info ?? '', true);
        if (($pdf['encrypt']['encrypted'] ?? null) !== false
            || ($pdf['acroform']['hasacroform'] ?? null) !== false
            || self::hasSignature($path)) {
            return false;
        }

        $pages = self::run(['qpdf', '--show-npages', $path]);
        if ($pages === null || (int) $pages < 1) {
            return false;
        }

        // Compress streams and object tables without rasterizing text or resampling scans.
        return self::run([
            'qpdf', '--suppress-recovery', '--object-streams=generate', '--recompress-flate',
            '--compression-level=9', '--preserve-unreferenced', '--remove-unreferenced-resources=no',
            $path, $candidate,
        ]) !== null
            && self::run(['qpdf', '--check', $candidate]) !== null
            && self::run(['qpdf', '--show-npages', $candidate]) === $pages;
    }

    // A certification signature can exist outside the interactive form.
    private static function hasSignature(string $path): bool
    {
        $stream = fopen($path, 'rb');
        if (!$stream) {
            return true;
        }
        try {
            $tail = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || str_contains($tail . $chunk, '/ByteRange')) {
                    return true;
                }
                $tail = substr($chunk, -9);
            }
            return false;
        } finally {
            fclose($stream);
        }
    }

    /** Run a fixed tool without a shell. Any warning, timeout or unavailable tool keeps the original. */
    // Execute an optimizer process with the configured resource and time limits.
    private static function run(array $args): ?string
    {
        // Bound time, memory (512 MiB) and output (150 MiB) for untrusted documents.
        $command = [
            '/usr/bin/timeout', '-k', '1s', '8s',
            '/usr/bin/prlimit', '--as=536870912', '--fsize=157286400', '--core=0', '--',
            ...$args,
        ];
        $process = @proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes, null, ['PATH' => '/usr/local/bin:/usr/bin:' . dirname(__DIR__, 2) . '/vendor/bin']);

        if (!is_resource($process)) {
            return null;
        }

        // Metadata can grow with the number of form fields. Never buffer the whole document.
        $output = stream_get_contents($pipes[1], 65536);
        fclose($pipes[1]);
        $status = proc_close($process);
        return $status === 0 && $output !== false ? trim($output) : null;
    }
}
