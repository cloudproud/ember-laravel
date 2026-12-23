<?php

declare(strict_types=1);

namespace Ember\Laravel;

use Ember\Config;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Contracts\Client as OctaneClient;

final class EmberServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__ . '/../config/ember.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'ember');
        $this->app->bind(Config::class, static function ($app): Config {
            $settings = $app['config']['ember'];
            $driver = $settings['driver'];
            $enabled = $settings['enabled'] === true;
            if ($driver === 'ini') {
                $config = Config::fromIni();
                $config->enabled = $enabled && $config->enabled;
                $config->service = (string) $settings['service'];
                foreach (['api_url' => 'apiUrl', 'redact' => 'redact', 'identity_key_file' => 'identityKeyFile'] as $key => $name) {
                    if (trim((string) $settings[$key]) !== '') {
                        $config->$name = trim((string) $settings[$key]);
                    }
                }
                return $config;
            }
            // Incomplete configuration must not silently select the agent.
            $valid = match ($driver) {
                'php' => str_starts_with((string) $settings['queue_path'], '/') && $settings['node'] !== '',
                'native' => str_starts_with((string) $settings['key_file'], '/') && $settings['node'] !== '',
                'agent' => str_starts_with((string) $settings['socket'], '/'),
                default => false,
            };
            return new Config(
                socket: (string) $settings['socket'], captureLimit: (int) $settings['capture_limit'],
                trustedProxies: $settings['trusted_proxies'], enabled: $enabled && $valid,
                service: (string) $settings['service'], actor: (string) $settings['actor'],
                keyFile: $driver === 'native' ? (string) $settings['key_file'] : '',
                node: $driver === 'native' ? (string) $settings['node'] : '',
                nativeLibrary: (string) $settings['native_library'],
                phpQueue: $driver === 'php' ? (string) $settings['queue_path'] : '',
                apiUrl: trim((string) $settings['api_url']), redact: trim((string) $settings['redact']),
                identityKeyFile: trim((string) $settings['identity_key_file']),
            );
        });
    }

    public function boot(): void
    {
        $settings = $this->app['config']['ember'];
        if ($this->app->runningInConsole()) {
            $this->commands([Console\Install::class, Console\Status::class, Console\Drain::class]);
            $this->publishes([self::CONFIG => $this->app->configPath('ember.php')], 'ember-config');
            if ($settings['enabled'] && $settings['schedule_drain'] && $settings['driver'] === 'php') {
                $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                    $schedule->command('ember:drain')->everyMinute();
                });
            }
        }
        if ($settings['enabled'] !== true) {
            return;
        }
        try {
            $config = $this->app->make(Config::class);
            if ($config->enabled) {
                $capture = new Instrumentation($config, $settings['traces'] === true, $settings['principal'] === true);
                $capture->listen($this->app['events']);
                if ($this->app->resolved('db')) {
                    array_map($capture->watch(...), $this->app['db']->getConnections());
                }
                if (!$this->app->runningInConsole() && !$this->app->bound(OctaneClient::class)) {
                    $capture->startWeb($this->app['request']);
                }
            }
        } catch (\Throwable) {
            // Instrumentation must never prevent Laravel from booting.
        }
    }
}
