<?php

namespace App\Logging;

use Illuminate\Log\Logger;

class ConfigureSensitiveRedaction
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (method_exists($monolog, 'pushProcessor')) {
            $monolog->pushProcessor(new RedactSensitiveProcessor());
        }
    }
}
