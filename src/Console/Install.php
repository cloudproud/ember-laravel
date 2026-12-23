<?php

declare(strict_types=1);

namespace Ember\Laravel\Console;

use Ember\Pure\Worker;
use RuntimeException;

final class Install extends WorkerCommand
{
    protected $signature = 'ember:install';
    protected $description = 'Prepare the private Ember PHP queue without contacting Ember';

    protected function runWorker(Worker $worker): int
    {
        try {
            $worker->prepare();
        } catch (RuntimeException) {
            $this->error('Cannot prepare queue. Check the existing private directory (0700), key file, node and redaction settings.');
            return self::FAILURE;
        }
        $this->info('Queue ready.');
        return self::SUCCESS;
    }
}
