<?php
// Create and open password-protected backup ZIPs; package data from BackupData, verify the manifest and manage archive paths.

namespace App\Helpers;

use App\Models\BackupData;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Ramsey\Uuid\Uuid;
use Throwable;
use ZipArchive;

final class BackupArchive
{
    public function __construct(private BackupData $model, private string $directory)
    {
    }

    // Export the allowed data, write the ZIP payload and manifest, and record the archive catalogue.
    public function create(?array $scope, string $actor): string
    {
        $this->assertAvailable();
        set_time_limit(0);
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new DomainException('archive_failed');
        }
        $denyFile = $this->directory . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($denyFile) && file_put_contents($denyFile, "Require all denied\n", LOCK_EX) === false) {
            throw new DomainException('archive_failed');
        }
        $id = Uuid::uuid4()->toString();
        $key = bin2hex(random_bytes(24));
        $payload = tmpfile();
        if (!$payload) {
            throw new DomainException('archive_failed');
        }
        $zipPath = $this->path($id);
        $zip = new ZipArchive();
        $open = false;
        try {
            $tables = $this->model->export($scope, $payload);
            fflush($payload);
            $payloadPath = stream_get_meta_data($payload)['uri'];
            $manifest = json_encode([
                'version' => 1, 'id' => $id, 'scope' => $scope, 'tables' => $tables,
                'created_at' => (new DateTimeImmutable('now', new DateTimeZone(EthiopianDateHelper::TIME_ZONE)))->format(DATE_ATOM),
                'sha256' => hash_file('sha256', $payloadPath),
                'payload_bytes' => fstat($payload)['size'],
            ], JSON_THROW_ON_ERROR);
            $metadata = json_encode(['manifest' => $manifest, 'signature' => $this->sign($manifest)], JSON_THROW_ON_ERROR);
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new DomainException('archive_failed');
            }
            $open = true;
            if (!$zip->addFromString('manifest.json', $metadata) || !$zip->addFile($payloadPath, 'snapshot.ndjson')
                || !$zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256, $key)
                || !$zip->setEncryptionName('snapshot.ndjson', ZipArchive::EM_AES_256, $key)) {
                throw new DomainException('archive_failed');
            }
            if (!$zip->close()) {
                throw new DomainException('archive_failed');
            }
            $open = false;
            chmod($zipPath, 0600);
            $size = filesize($zipPath);
            if (!$size) {
                throw new DomainException('archive_failed');
            }
            $this->model->remember($id, $scope, $key, $size, $actor);
            return $id;
        } catch (Throwable $error) {
            if ($open) {
                $zip->close();
            }
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
            throw $error;
        } finally {
            fclose($payload);
        }
    }

    // Validate the archive, verify its manifest and read the backup payload using the provided key.
    public function open(string $file, #[\SensitiveParameter] string $key): array
    {
        $this->assertAvailable();
        $zip = new ZipArchive();
        if (!preg_match('/\A[a-f0-9]{48}\z/', $key) || $zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new DomainException('invalid_archive');
        }
        $payload = null;
        try {
            $zip->setPassword($key);
            if ($zip->numFiles !== 2 || !($metadata = $zip->getFromName('manifest.json', 1024 * 1024))) {
                throw new DomainException('invalid_archive');
            }
            $meta = json_decode($metadata, true);
            if (!is_string($meta['signature'] ?? null) || !is_string($meta['manifest'] ?? null)
                || !hash_equals($this->sign($meta['manifest']), $meta['signature'])) {
                throw new DomainException('invalid_archive');
            }
            $manifest = json_decode($meta['manifest'], true, flags: JSON_THROW_ON_ERROR);
            $size = $manifest['payload_bytes'] ?? null;
            if (($manifest['version'] ?? null) !== 1 || !is_array($manifest['tables'] ?? null)
                || !array_key_exists('scope', $manifest) || !is_string($manifest['sha256'] ?? null)
                || !is_string($manifest['id'] ?? null) || !Uuid::isValid($manifest['id']) || !is_int($size)
                || $size < 0 || ($zip->statName('snapshot.ndjson')['size'] ?? null) !== $size) {
                throw new DomainException('incompatible_archive');
            }
            $source = $zip->getStream('snapshot.ndjson');
            $payload = tmpfile();
            if (!$source || !$payload) {
                throw new DomainException('invalid_archive');
            }
            try {
                if (stream_copy_to_stream($source, $payload, $size + 1) !== $size) {
                    throw new DomainException('invalid_archive');
                }
            } finally {
                fclose($source);
            }
            fflush($payload);
            $hash = hash_file('sha256', stream_get_meta_data($payload)['uri']);
            if (!is_string($hash) || !hash_equals($manifest['sha256'], $hash)) {
                throw new DomainException('invalid_archive');
            }
            rewind($payload);
            return [$manifest, $payload];
        } catch (Throwable $error) {
            if (is_resource($payload)) {
                fclose($payload);
            }
            throw $error;
        } finally {
            $zip->close();
        }
    }

    public function path(string $id): string
    {
        if (!Uuid::isValid($id)) {
            throw new DomainException('invalid_archive');
        }
        return $this->directory . DIRECTORY_SEPARATOR . $id . '.zip';
    }

    private function assertAvailable(): void
    {
        if (!class_exists(ZipArchive::class) || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)
            || empty($_ENV['APP_KEY'])) {
            throw new DomainException('archive_unavailable');
        }
    }

    // Produce the integrity signature used to validate backup manifests.
    private function sign(string $manifest): string
    {
        return hash_hmac('sha256', 'HRM database backup v1:' . $manifest, $_ENV['APP_KEY']);
    }
}
