<?php

namespace pragmatic\webtoolkit\jobs;

use craft\queue\BaseJob;
use pragmatic\webtoolkit\PragmaticWebToolkit;

/**
 * Asks the server who answers /robots.txt and publishes the file if it isn't Craft.
 */
class CheckRobotsFileJob extends BaseJob
{
    public function execute($queue): void
    {
        PragmaticWebToolkit::$plugin->seoRobotsFile->sync(true);
    }

    protected function defaultDescription(): ?string
    {
        return 'Comprobando robots.txt';
    }
}
