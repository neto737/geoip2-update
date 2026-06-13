<?php

declare(strict_types=1);

/*
 * This file is part of neto737\GeoIP2Update.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace neto737\GeoIP2Update;

/**
 * These libraries are included in the Composer assembly
 * and do not need to be included as a dependency when updating databases through Composer.
 */

use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutput;

class ComposerConsole extends Client
{
    #[\Override]
    protected function download(string $editionId): void
    {
        $progressBar = new ProgressBar((new ConsoleOutput()), 100);
        $progressBar->setFormat("  - Upgrading {$editionId}: [%bar%] %percent:3s%%");
        $progressBar->setRedrawFrequency(1);
        $progressBar->start();
        $progressBarFinish = false;

        $ch = curl_init($this->getRequestUrl($editionId));
        $fh = fopen($this->getArchiveFile($editionId), 'wb');
        curl_setopt_array($ch, [
            CURLOPT_USERAGENT        => 'Otpusk.com',
            CURLOPT_HTTPGET          => true,
            CURLOPT_HEADER           => false,
            CURLOPT_FILE             => $fh,
            CURLOPT_NOPROGRESS       => false,
            CURLOPT_PROGRESSFUNCTION => static function (\CurlHandle $_resource, int $download_size = 0, int $downloaded = 0, int $_uploadSize = 0, int $_uploaded = 0) use ($progressBar, &$progressBarFinish): void {
                if ($download_size && !$progressBarFinish) {
                    if ($downloaded < $download_size) {
                        $progressBar->setProgress((int) round(($downloaded / $download_size) * 100, 0, PHP_ROUND_HALF_DOWN));
                    } else {
                        $progressBar->finish();
                        $progressBarFinish = true;
                        echo PHP_EOL;
                    }
                }
            },
        ]);

        $response  = curl_exec($ch);
        $curlError = curl_error($ch);
        fclose($fh);

        if ($response === false) {
            $this->errorUpdateEditions[$editionId] = "Error download \"{$editionId}\": {$curlError}";
        }
    }
}
