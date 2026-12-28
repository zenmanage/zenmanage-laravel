<?php

declare(strict_types=1);

namespace Zenmanage\Laravel\Logging;

use Illuminate\Support\Facades\Facade;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Passes the PHP SDK's warnings and errors about the rules on to the app's log, and nothing else.
 *
 * The SDK also logs every step of a load, and warns for each usage report that fails and each flag without a value. A new
 * Laravel app logs everything from the debug level up, so all of that would add lines to its log on every request.
 *
 * @internal
 */
final class RulesLogger extends AbstractLogger
{
    private const LEVELS = [
        LogLevel::WARNING,
        LogLevel::ERROR,
        LogLevel::CRITICAL,
        LogLevel::ALERT,
        LogLevel::EMERGENCY,
    ];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (false === in_array($level, self::LEVELS, true) || 1 !== preg_match('/\brules\b/i', (string) $message)) {
            return;
        }

        try {
            // Looked up for each message: Octane gives each request an app of its own, and a test can replace the log
            $app = Facade::getFacadeApplication();

            if (true !== $app?->bound('log')) {
                return;
            }

            $log = $app->make('log');

            if ($log instanceof LoggerInterface) {
                $log->log($level, $message, $context);
            }
        } catch (\Throwable) {
            // A log that can't be written must not break a flag check
        }
    }
}
