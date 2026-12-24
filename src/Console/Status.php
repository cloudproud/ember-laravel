<?php

declare(strict_types=1);

namespace Ember\Laravel\Console;

use Ember\Client;
use Ember\Config;
use Ember\Pure\Worker;
use Illuminate\Console\Command;

final class Status extends Command
{
    protected $signature = 'ember:status';
    protected $description = 'Show local Ember settings and the last known PHP queue acknowledgement';

    public function handle(): int
    {
        $driver = config('ember.driver');
        if (!in_array($driver, ['php', 'native', 'agent', 'ini'], true)) {
            $this->error('Set EMBER_DRIVER to php, native, agent or ini.');
            return self::FAILURE;
        }

        $config = app(Config::class);
        $backend = (new Client($config))->backend();
        $this->line('Enabled: ' . (config('ember.enabled') ? 'yes' : 'no'));
        $this->line('Driver: ' . $driver);
        $this->line('SDK backend: ' . $backend);
        $this->line('Traces: ' . (config('ember.traces') ? 'on' : 'off'));
        $this->line('Principal: ' . (config('ember.principal') ? 'on' : 'off'));

        $redaction = array_keys(array_filter(['rules' => trim($config->redact), 'identity key' => trim($config->identityKeyFile)],
            static fn(string $setting): bool => $setting !== ''));
        $this->line('Redaction: secret names' . implode('', array_map(static fn(string $name): string => ", $name", $redaction)));
        if ($redaction && in_array($backend, ['agent', 'extension'], true)) {
            $this->warn('The ' . $backend . ' ignores EMBER_REDACT and EMBER_IDENTITY_KEY_FILE. Set the rules in the host agent.');
        }

        if ($backend === 'php') {
            $last = Worker::lastSuccess($config->phpQueue);
            $this->line('Last acknowledgement: ' . ($last === null ? 'unknown' : gmdate(DATE_RFC3339, $last)));
            if ($missing = Worker::missing()) {
                $this->error('Missing PHP worker requirements: ' . implode(', ', $missing));
                return self::FAILURE;
            }
        } elseif ($backend === 'disabled' && config('ember.enabled') && $driver !== 'ini') {
            $this->error('Check the Ember settings for the selected driver.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
