<?php

declare(strict_types=1);

use Ember\Protobuf as Pb;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Symfony\Component\Console\Output\BufferedOutput;

(static function (Application $app, string $tmp): void {
    $settings = config('ember');
    $previous = getenv('EMBER_WORKER_KEY_FILE');
    $queue = $tmp . '/artisan-queue';
    $keyFile = $tmp . '/private-worker.key';
    $kernel = $app->make(Kernel::class);
    $call = static function (string $command, int $expected) use ($kernel, $tmp): string {
        $output = new BufferedOutput();
        $code = $kernel->call($command, [], $output);
        $text = $output->fetch();
        check(!str_contains($text, $tmp) && !str_contains($text, 'emberkey1_'), "$command exposed worker settings");
        check($code === $expected, "$command expected exit $expected, got $code");
        return $text;
    };

    try {
        config(['ember.enabled' => true, 'ember.driver' => 'php', 'ember.queue_path' => $queue,
            'ember.node' => 'shop', 'ember.traces' => true, 'ember.principal' => false]);
        putenv('EMBER_WORKER_KEY_FILE');
        check(str_contains($call('ember:install', 1), 'EMBER_WORKER_KEY_FILE'), 'Missing worker key guidance');
        $call('ember:drain', 1);
        putenv('EMBER_WORKER_KEY_FILE=' . $keyFile);

        // Ephemeral checksummed ConnectionKey. No valid submission is queued, so no registration is attempted.
        $wire = Pb::str(1, 'http://127.0.0.1') . Pb::bytes(2, random_bytes(16)) . Pb::bytes(3, random_bytes(32));
        file_put_contents($keyFile, 'emberkey1_' . sodium_bin2base64($wire . hash('crc32b', $wire, true),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING));
        $call('ember:install', 1);
        check(!file_exists($queue), 'Install must not create the queue directory');
        mkdir($queue, 0700);
        chmod($queue, 0755);
        $call('ember:install', 1);
        chmod($queue, 0700);
        $call('ember:install', 0);
        $call('ember:install', 0);
        $report = json_decode($call('ember:drain', 0), true, flags: JSON_THROW_ON_ERROR);
        check($report === ['accepted' => 0, 'dropped' => 0, 'reason' => 'empty', 'lastSuccess' => null],
            'Empty drain must report no delivery');

        // The settings must reach the worker: it refuses invalid ones before it takes anything from the queue.
        ini_set('error_log', '/dev/null');
        foreach (['ember.redact' => '!', 'ember.identity_key_file' => $tmp . '/missing.key'] as $key => $value) {
            config([$key => $value]);
            $call('ember:install', 1);
            $text = $call('ember:drain', 1);
            check(str_contains($text, '"reason":"redaction"') && str_contains($text, 'EMBER_REDACT'), "$key did not stop the worker");
            config([$key => '']);
        }
        ini_restore('error_log');

        file_put_contents($queue . '/0', 'incomplete');
        config(['ember.node' => 'other']);
        $call('ember:install', 1);
        $call('ember:drain', 1);
        config(['ember.node' => 'shop']);
        $report = json_decode($call('ember:drain', 1), true, flags: JSON_THROW_ON_ERROR);
        check($report['reason'] === 'invalid' && $report['dropped'] === 1, 'Only the correct worker may consume slots');

        putenv('EMBER_WORKER_KEY_FILE');
        $status = $call('ember:status', 0);
        check(str_contains($status, 'SDK backend: php') && str_contains($status, 'Last acknowledgement: unknown'),
            'No delivery must not imply a healthy sender');
        file_put_contents($queue . '/worker', '0 1700000000');
        check(str_contains($call('ember:status', 0), gmdate(DATE_RFC3339, 1700000000)),
            'Status reads the last acknowledgement without credentials');

        putenv('EMBER_WORKER_KEY_FILE=' . $keyFile);
        config(['ember.enabled' => false]);
        $call('ember:drain', 1);
        config(['ember.enabled' => true, 'ember.driver' => 'agent']);
        $call('ember:install', 1);
        $call('ember:drain', 1);
        $status = $call('ember:status', 0);
        check(str_contains($status, 'SDK backend: agent') && !str_contains($status, 'ignores'), 'Status must resolve the selected transport');
        config(['ember.redact' => 'query.private']);
        $status = $call('ember:status', 0);
        check(str_contains($status, 'The agent ignores EMBER_REDACT') && !str_contains($status, 'private'),
            'Status must say that the agent ignores the rules');
        config(['ember.driver' => 'php']);
        $status = $call('ember:status', 0);
        check(str_contains($status, 'Redaction: secret names, rules') && !str_contains($status, 'ignores'), 'The PHP worker applies the rules');
        config(['ember.redact' => '']);
        config(['ember.driver' => 'emberkey1_invalid']);
        $call('ember:status', 1);
    } finally {
        config(['ember' => $settings]);
        putenv($previous === false ? 'EMBER_WORKER_KEY_FILE' : 'EMBER_WORKER_KEY_FILE=' . $previous);
        if (is_file($keyFile)) {
            unlink($keyFile);
        }
        if (is_dir($queue)) {
            foreach (glob($queue . '/*') as $path) {
                unlink($path);
            }
            rmdir($queue);
        }
    }
})($app, $tmp);
