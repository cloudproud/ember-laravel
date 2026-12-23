<?php

declare(strict_types=1);

namespace Ember\Laravel\Console;

use Ember\Pure\Worker;

final class Drain extends WorkerCommand
{
    protected $signature = 'ember:drain';
    protected $description = 'Deliver one bounded batch from the Ember PHP queue';

    protected function runWorker(Worker $worker): int
    {
        $report = $worker->runOnce();
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));
        if ($report['reason'] === 'redaction') {
            $this->error('Nothing was sent. Check EMBER_REDACT and EMBER_IDENTITY_KEY_FILE.');
        }
        return in_array($report['reason'], ['ok', 'empty', 'busy'], true) && !$report['dropped']
            ? self::SUCCESS : self::FAILURE;
    }
}
