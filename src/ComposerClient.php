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

use Composer\Factory;
use Composer\Script\Event;
use Symfony\Component\Console\Output\ConsoleOutput;

/** Updates databases through a call from Composer. */
class ComposerClient
{
    public static function run(Event $event): void
    {
        $extra  = $event->getComposer()->getPackage()->getExtra();
        $params = $extra[__METHOD__] ?? [];

        if (isset($params['dir'])) {
            $params['dir'] = realpath(str_replace('@composer', realpath(dirname(Factory::getComposerFile())), $params['dir']));
            $params['dir'] = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $params['dir']);
        }

        if (isset($params['geoipConfFile'])) {
            $params['geoipConfFile'] = realpath(str_replace('@composer', realpath(dirname(Factory::getComposerFile())), $params['geoipConfFile']));
            $params['geoipConfFile'] = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $params['geoipConfFile']);
        }

        $client = new ComposerConsole($params);
        $client->run();

        $output = new ConsoleOutput();

        foreach ($client->updated() as $info) {
            $output->writeln("<fg=green>{$info}</>");
        }

        $errorsArray = $client->errors();

        if (!empty($errorsArray)) {
            $output->writeln('<fg=red>GeoIP2 database update error:</>');
        }

        foreach ($errorsArray as $error) {
            $output->writeln("<fg=red>- {$error}</>");
        }
    }
}
