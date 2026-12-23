<?php

declare(strict_types=1);

namespace Ember\Laravel\Console;

use Ember\Client;
use Ember\Config;
use Ember\Pure\Worker;
use Illuminate\Console\Command;

abstract class WorkerCommand extends Command
{
    final public function handle(): int
    {
        if (PHP_SAPI !== 'cli' || !config('ember.enabled') || config('ember.driver') !== 'php') {
            $this->error('Run from the CLI with EMBER_ENABLED=true and EMBER_DRIVER=php.');
            return self::FAILURE;
        }

        $queue = config('ember.queue_path');
        $node = config('ember.node');
        if (!is_string($queue) || !str_starts_with($queue, '/') || !is_string($node) || $node === '') {
            $this->error('Set an absolute EMBER_QUEUE_PATH and the service node in EMBER_NODE.');
            return self::FAILURE;
        }
        $config = app(Config::class);
        if ((new Client($config))->backend() !== 'php' || $config->phpQueue !== $queue) {
            $this->error('The SDK is not using the configured PHP queue. Check the Ember extension and settings.');
            return self::FAILURE;
        }
        if ($missing = Worker::missing()) {
            $this->error('Missing PHP worker requirements: ' . implode(', ', $missing));
            return self::FAILURE;
        }

        $keyFile = getenv('EMBER_WORKER_KEY_FILE');
        if ($keyFile === false || !str_starts_with($keyFile, '/')) {
            $this->error('Set EMBER_WORKER_KEY_FILE to an absolute path in the worker environment only.');
            return self::FAILURE;
        }
        return $this->runWorker(new Worker($queue, $keyFile, $node, apiUrl: $config->apiUrl,
            redact: $config->redact, identityKeyFile: $config->identityKeyFile));
    }

    abstract protected function runWorker(Worker $worker): int;
}
