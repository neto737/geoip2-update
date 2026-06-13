<?php

declare(strict_types=1);

/*
 * This file is part of neto737\GeoIP2Update.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace neto737\GeoIP2Update;

class Client
{
    public const string TYPE_MMDB = 'mmdb';
    public const string TYPE_CSV  = 'csv';

    public const string ARCHIVE_GZ  = 'tar.gz';
    public const string ARCHIVE_ZIP = 'zip';

    protected const string URL_API             = 'https://download.maxmind.com/app/geoip_download';
    protected const string LAST_MODIFIED_FILE  = 'last-modified.txt';

    protected const array REMOTE_EDITIONS = [
        'GeoLite2-ASN'        => self::TYPE_MMDB,
        'GeoLite2-City'       => self::TYPE_MMDB,
        'GeoLite2-Country'    => self::TYPE_MMDB,

        'GeoIP2-ASN'          => self::TYPE_MMDB,
        'GeoIP2-City'         => self::TYPE_MMDB,
        'GeoIP2-Country'      => self::TYPE_MMDB,

        'GeoLite2-ASN-CSV'    => self::TYPE_CSV,
        'GeoLite2-City-CSV'   => self::TYPE_CSV,
        'GeoLite2-Country-CSV' => self::TYPE_CSV,

        'GeoIP2-ASN-CSV'      => self::TYPE_CSV,
        'GeoIP2-City-CSV'     => self::TYPE_CSV,
        'GeoIP2-Country-CSV'  => self::TYPE_CSV,
    ];

    protected const array REMOTE_TYPES = [
        self::TYPE_MMDB => self::ARCHIVE_GZ,
        self::TYPE_CSV  => self::ARCHIVE_ZIP,
    ];

    /**
     * @var string Your account's actual license key in www.maxmind.com.
     * @link https://support.maxmind.com/account-faq/license-keys/where-do-i-find-my-license-key/
     */
    public ?string $license_key = null;

    /**
     * @var string[] Database editions list to update.
     * @link https://www.maxmind.com/en/accounts/current/geoip/downloads/
     */
    public array $editions = [
        'GeoLite2-ASN',
        'GeoLite2-City',
        'GeoLite2-Country',
    ];

    /** @var string Destination directory where database copies are stored. */
    public ?string $dir = null;

    protected array $updated             = [];
    protected array $errors              = [];
    protected array $errorUpdateEditions = [];

    public function __construct(array $params)
    {
        $this->setConfParams($params);

        $this->license_key = $params['license_key'] ?? $this->license_key;
        $this->dir         = $params['dir']         ?? $this->dir;
        $this->editions    = (array) ($params['editions'] ?? $this->editions);

        foreach (array_keys($params) as $key) {
            if (!in_array($key, ['license_key', 'dir', 'editions'], true)) {
                $this->errors[] = "The \"{$key}\" parameter does not exist. Just remove it from the options. See https://github.com/neto737/geoip2-update";
            }
        }

        $this->editions = array_unique($this->editions);
    }

    public function updated(): array
    {
        return $this->updated;
    }

    public function errors(): array
    {
        return array_merge($this->errors, array_values($this->errorUpdateEditions));
    }

    public function run(): void
    {
        if (!$this->validate()) {
            return;
        }

        foreach ($this->editions as $editionId) {
            $this->updateEdition($editionId);
        }
    }

    protected function setConfParams(array &$params): void
    {
        if (!array_key_exists('geoipConfFile', $params)) {
            return;
        }

        if (is_file($params['geoipConfFile']) && is_readable($params['geoipConfFile'])) {
            $confParams = [];
            foreach (file($params['geoipConfFile']) as $line) {
                $confString = trim($line);
                if (preg_match('/^\s*(?P<name>LicenseKey|EditionIDs)\s+(?P<value>([\w-]+\s*)+)$/', $confString, $matches)) {
                    $confParams[$matches['name']] = $matches['name'] === 'EditionIDs'
                        ? array_values(array_filter(explode(' ', $matches['value']), static fn(string $val): bool => trim($val) !== ''))
                        : trim($matches['value']);
                }
            }
            $this->license_key = $confParams['LicenseKey'] ?? $this->license_key;
            $this->editions    = $confParams['EditionIDs']  ?? $this->editions;
        } else {
            $this->errors[] = 'The geoipConfFile parameter was specified, but the file itself is missing or unreadable. See https://github.com/neto737/geoip2-update';
        }

        unset($params['geoipConfFile']);
    }

    protected function validate(): bool
    {
        if (!empty($this->errors)) {
            return false;
        }

        if (!is_dir($this->dir) || !is_writable($this->dir)) {
            $this->errors[] = sprintf(
                'Destination directory %s.',
                empty($this->dir) ? 'not specified' : "{$this->dir} is not writable"
            );
        }

        if (empty($this->license_key)) {
            $this->errors[] = 'You must specify your license_key https://support.maxmind.com/account-faq/license-keys/where-do-i-find-my-license-key/';
        }

        if (empty($this->editions)) {
            $this->errors[] = 'No GeoIP revision names are specified for the update. Specify the "editions" parameter in the config. See https://github.com/neto737/geoip2-update';
        }

        return empty($this->errors);
    }

    protected function updateEdition(string $editionId): void
    {
        if (!array_key_exists($editionId, self::REMOTE_EDITIONS)) {
            $this->errorUpdateEditions[$editionId] = "The Edition ID: \"{$editionId}\" does not exist or is not currently supported for updating.";
            return;
        }

        if ($this->getArchiveType($editionId) === self::ARCHIVE_ZIP && !class_exists('\ZipArchive')) {
            $this->errorUpdateEditions[$editionId] = 'PHP zip extension is required to update csv databases. See https://www.php.net/manual/en/zip.installation.php to install zip php extension.';
            return;
        }

        $newFileRequestHeaders = $this->headers($editionId);
        if (!empty($this->errorUpdateEditions[$editionId])) {
            return;
        }

        $remoteFileLastModified = (new \DateTimeImmutable($newFileRequestHeaders['last-modified'][0]))->getTimestamp();
        $lastModifiedPath       = $this->getEditionDirectory($editionId) . DIRECTORY_SEPARATOR . self::LAST_MODIFIED_FILE;
        $localFileLastModified  = is_file($lastModifiedPath) ? (int) file_get_contents($lastModifiedPath) : 0;

        if ($remoteFileLastModified === $localFileLastModified) {
            $this->updated[] = "{$editionId} does not need to be updated.";
            return;
        }

        $this->download($editionId);
        if (!empty($this->errorUpdateEditions[$editionId])) {
            return;
        }

        $this->extract($editionId);
        if (!empty($this->errorUpdateEditions[$editionId])) {
            return;
        }

        file_put_contents($lastModifiedPath, $remoteFileLastModified);
        $this->updated[] = "{$editionId} has been updated.";
    }

    protected function getRequestUrl(string $editionId): string
    {
        return self::URL_API . '?' . http_build_query([
            'edition_id'  => $editionId,
            'suffix'      => $this->getArchiveType($editionId),
            'license_key' => $this->license_key,
        ]);
    }

    protected function getArchiveType(string $editionId): string
    {
        return self::REMOTE_TYPES[self::REMOTE_EDITIONS[$editionId]];
    }

    protected function getArchiveFile(string $editionId): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $editionId . '.' . $this->getArchiveType($editionId);
    }

    protected function getEditionDirectory(string $editionId): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $editionId;
    }

    protected function headers(string $editionId): array
    {
        $headers = [];
        $ch      = curl_init($this->getRequestUrl($editionId));
        curl_setopt_array($ch, [
            CURLOPT_USERAGENT      => 'Otpusk.com',
            CURLOPT_HEADER         => true,
            CURLOPT_NOBODY         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curl, string $header) use (&$headers): int {
                $headerArray = explode(':', $header, 2);
                if (count($headerArray) >= 2) {
                    $headers[strtolower(trim($headerArray[0]))][] = trim($headerArray[1]);
                }
                return strlen($header);
            },
        ]);

        curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode !== 200) {
            $this->errorUpdateEditions[$editionId] = match ($httpCode) {
                401     => "Error downloading \"{$editionId}\". Invalid license key.",
                403     => "Error downloading \"{$editionId}\". Invalid product ID or subscription expired for \"{$editionId}\".",
                404     => "Edition ID: \"{$editionId}\" not found in maxmind.com. The remote server responded with a \"{$httpCode}\" error.",
                0       => "Error downloading \"{$editionId}\". The remote server is not available.",
                default => "Error downloading \"{$editionId}\". The remote server responded with a \"{$httpCode}\" error.",
            };
        }

        if (empty($headers['content-disposition']) && empty($this->errorUpdateEditions[$editionId])) {
            $this->errorUpdateEditions[$editionId] = "Edition ID: \"{$editionId}\" not found in maxmind.com";
        }

        if (!empty($this->errorUpdateEditions[$editionId])) {
            return [];
        }

        return $headers;
    }

    protected function download(string $editionId): void
    {
        $ch = curl_init($this->getRequestUrl($editionId));
        $fh = fopen($this->getArchiveFile($editionId), 'wb');
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET        => true,
            CURLOPT_HEADER         => false,
            CURLOPT_CUSTOMREQUEST  => 'GET',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FILE           => $fh,
        ]);
        $response  = curl_exec($ch);
        $curlError = curl_error($ch);
        fclose($fh);

        if ($response === false) {
            $this->errorUpdateEditions[$editionId] = "Error download \"{$editionId}\": {$curlError}";
        }
    }

    protected function extract(string $editionId): void
    {
        if ($this->getArchiveType($editionId) === self::ARCHIVE_GZ) {
            $phar = new \PharData($this->getArchiveFile($editionId));
            $phar->extractTo($this->dir, null, true);
        } else {
            $zip = new \ZipArchive();
            $zip->open($this->getArchiveFile($editionId));
            $zip->extractTo($this->dir);
            $zip->close();
        }

        unlink($this->getArchiveFile($editionId));

        if (!is_dir($this->getEditionDirectory($editionId))) {
            mkdir($this->getEditionDirectory($editionId));
        }

        $directories = new \DirectoryIterator($this->dir);
        foreach ($directories as $directory) {
            if ($directory->isDir() && preg_match('/^' . $editionId . '[_\d]+$/i', $directory->getFilename())) {
                $newEditionDirectory = new \DirectoryIterator($directory->getPathname());
                foreach ($newEditionDirectory as $item) {
                    if ($item->isFile()) {
                        rename($item->getPathname(), $this->getEditionDirectory($editionId) . DIRECTORY_SEPARATOR . $item->getFilename());
                    }
                }
                $this->deleteDirectory($directory->getPathname());
                break;
            }
        }
    }

    protected function deleteDirectory(string $directoryPath): void
    {
        if (!is_dir($directoryPath)) {
            return;
        }

        $directory = new \RecursiveDirectoryIterator($directoryPath, \FilesystemIterator::SKIP_DOTS);
        $children  = new \RecursiveIteratorIterator($directory, \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($children as $child) {
            $child->isDir() ? rmdir($child->getPathname()) : unlink($child->getPathname());
        }
        rmdir($directoryPath);
    }
}
