<?php

declare(strict_types=1);

use Ember\Client;
use Ember\Config;
use Ember\V1\Event;
use Ember\V1\Submission;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\{JobProcessing, JobProcessed, JobFailed};
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\{DB, Http, Route};
use Laravel\Octane\ApplicationGateway;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use Symfony\Component\Process\Process;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// Read one invocation at a time: an extra signal, event or span export is a failure.
function capture($socket, bool $http = true, bool $traces = true): array
{
    $read = static function () use ($socket): Submission {
        $data = stream_socket_recvfrom($socket, Client::MAX_SUBMISSION);
        check($data !== false && $data[0] === "\x01", 'Missing submission');
        $message = new Submission();
        $message->mergeFromString(substr($data, 1));
        return $message;
    };
    $start = $read()->getSignal();
    check($start?->getSignal() === 1, 'Expected one request start');
    $id = $start->getRequest();
    $event = $http ? $read()->getEvent() : null;
    check(!$http || $event?->getRequest() === $id, 'HTTP association');
    $spans = [];
    if ($traces) {
        $bytes = $read()->getTraces();
        check(!str_contains($bytes, 'sensitive'), 'Client input escaped into an instrumentation span');
        $export = new ExportTraceServiceRequest();
        $export->mergeFromString($bytes);
        foreach ($export->getResourceSpans()[0]->getScopeSpans()[0]->getSpans() as $span) {
            check(bin2hex($span->getTraceId()) === $id, 'Span linked to another invocation');
            $spans[$span->getName()] = $span;
        }
    }
    $end = $read()->getSignal();
    check($end?->getSignal() === 2 && $end->getRequest() === $id, 'Mismatched or missing end');
    check(stream_socket_recvfrom($socket, 1) === false, 'Duplicate capture');
    return [$event, $spans, $id];
}

function attributes($span): array
{
    $out = [];
    foreach ($span->getAttributes() as $attribute) {
        $out[$attribute->getKey()] = $attribute->getValue()->getStringValue();
    }
    return $out;
}

/** Answers one path without a route, as maintenance pages and redirects do. */
final class AnswersAbout
{
    public function handle(Request $request, Closure $next)
    {
        return $request->path() === 'about' ? response('') : $next($request);
    }
}

$tmp = $argv[1];
$loader = require $tmp . '/vendor/autoload.php';
$loader->addPsr4('', $tmp . '/proto');
$loader->addPsr4('Ember\\V1\\', $tmp . '/proto/Ember/V1');
$path = $tmp . '/agent.sock';
$env = ['EMBER_ENABLED' => 'true', 'EMBER_DRIVER' => 'agent', 'EMBER_SOCKET' => $path,
    'EMBER_PRINCIPAL' => 'true', 'EMBER_TRACES' => 'true', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'LOG_CHANNEL' => 'stderr', 'CACHE_STORE' => 'array'];
if (isset($argv[2])) {
    $env['EMBER_DRIVER'] = 'php';
    $env['EMBER_SCHEDULE_DRAIN'] = 'true';
    $env['EMBER_QUEUE_PATH'] = $tmp . '/queue';
    $env['EMBER_NODE'] = 'shop';
}
foreach ($env as $key => $value) {
    $_ENV[$key] = $value;
}
$app = Application::configure($tmp)->withMiddleware()->withExceptions()->create();
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
restore_exception_handler(); // Laravel's renders a failed check and exits 0.
if (isset($argv[2])) {
    $drains = array_filter($app->make(Schedule::class)->events(),
        static fn($event) => str_contains($event->command ?? '', 'ember:drain') && $event->expression === '* * * * *');
    check(count($drains) === 1, 'Expected one minute drain schedule');
    exit(0);
}
$socket = stream_socket_server('udg://' . $path, $errno, $errstr, STREAM_SERVER_BIND);
stream_set_blocking($socket, false);
require __DIR__ . '/commands.php';
check(Client::current() === null && stream_socket_recvfrom($socket, 1) === false, 'Commands must not trace the sender');
$kernel->call('list');
[, $command] = capture($socket, false);
check($command['artisan list']->getKind() === 1, 'Artisan command span');

Route::post('orders/{order}/refund/{method?}', static function () {
    event(new Authenticated('web', new GenericUser(['id' => 42])));
    DB::select('SELECT ? AS sensitive', ['sensitive']);
    Http::fake(['*' => Http::response('sensitive', 502)]);
    Http::get('https://example.test/sensitive');
    return response('ok', 201);
});
Route::get('orders/{order}', static fn() => abort(404));
Route::get('fail', static fn() => response('failed', 500));
$send = static function (string $uri, string $verb, int $status, ?bool $matched = null) use ($app, $socket): array {
    $request = Request::create($uri, $verb, [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer sensitive', 'HTTP_ACCEPT' => 'application/json'], '{"amount":2}');
    $gateway = new ApplicationGateway($app, clone $app);
    $response = $gateway->handle($request);
    check($response->getStatusCode() === $status, "Unexpected status for $uri: " . $response->getStatusCode());
    $gateway->terminate($request, $response);
    check(Client::current() === null, 'Octane retained the previous request');
    return capture($socket, true, $matched ?? ($uri !== '/missing' && $status !== 405));
};
[$event, $spans, $first] = $send('/orders/123/refund', 'POST', 201);
$operation = 'POST /orders/{order}/refund/{method}';
$pairs = static function (Event $event): array {
    foreach ($event->getOperation() as $pair) {
        $out[] = [$pair->getKey(), $pair->getValue()];
    }
    return $out;
};
check($pairs($event) === [['method', 'POST'], ['route', '/orders/{order}/refund/{method}']] && $event->getPrincipal() === '42' && $event->getActor() === '', 'Route and principal');
check($event->getParts()[0]->getPairs()[0]->getValue() === '/orders/123/refund'
    && $event->getParts()[3]->getData() === '{"amount":2}' && $event->getParts()[4]->getPairs()[1]->getValue() === '2',
    'Request-local path, body or response size lost');
$root = $spans[$operation];
check($root->getKind() === 2 && attributes($root)['http.route'] === '/orders/{order}/refund/{method}'
    && attributes($root)['http.request.method'] === 'POST', 'Missing trace projection attributes');
$handler = $spans['Closure'];
check($handler->getParentSpanId() === $root->getSpanId() && $spans['db.query']->getParentSpanId() === $handler->getSpanId()
    && attributes($spans['db.query']) === ['db.system.name' => 'sqlite', 'db.operation.name' => 'SELECT'], 'Database role');
check($spans['http.client']->getParentSpanId() === $handler->getSpanId()
    && attributes($spans['http.client']) === ['http.request.method' => 'GET', 'url.scheme' => 'https', 'server.address' => 'example.test']
    && $spans['http.client']->getStatus()->getCode() === 2, 'Outbound HTTP failure');
[$event, , $second] = $send('/orders/24', 'GET', 404);
check($event->getPrincipal() === '' && $first !== $second && !$event->getUnmatched()
    && $pairs($event) === [['method', 'GET'], ['route', '/orders/{order}']], 'Matched 404 or cross-request state');
foreach ([['/missing', 404], ['/orders/24', 405]] as [$uri, $status]) {
    [$event] = $send($uri, 'PUT', $status);
    check($event->getUnmatched() && $pairs($event) === [['method', 'PUT'], ['route', '/index.php']], 'Unmatched route');
}
[, $failed] = $send('/fail', 'GET', 500);
check($failed['GET /fail']->getStatus()->getCode() === 2, 'Server failure not recorded');

// Every HTTP case of the operation standard, judged by its own checker (needs Python 3).
$app->make(HttpKernel::class)->pushMiddleware(AnswersAbout::class);
$results = [];
foreach (json_decode(file_get_contents(__DIR__ . '/vectors/operations.json'), true)['cases'] as $case) {
    $app['router']->setRoutes(new RouteCollection());
    // PHP learns that a client left only from output, so an aborted request ends as any other.
    $status = $case['response'] ?? $case['status'];
    if ($case['route'] !== null) {
        [$template, $method] = array_reverse(explode(' ', $case['route'])) + [1 => null];
        $mount = $case['mount'] ?? '';
        Route::prefix($mount)->group(static function () use ($case, $template, $method, $mount, $status): void {
            Route::match([$method ?? $case['request']['method']], substr($template, strlen($mount)),
                static fn() => ($case['ends'] ?? '') === 'handler_failed' ? throw new Exception('synthetic') : response('', $status));
        });
    }
    ['method' => $method, 'target' => $target] = $case['request'];
    [$event] = $send($target, $method, $case['status'], $case['route'] !== null && $case['status'] !== 405);
    $results[$case['name']] = json_decode($event->serializeToJsonString(), true);
}
file_put_contents($tmp . '/operations.json', json_encode($results, JSON_THROW_ON_ERROR));
$checker = new Process(['python3', __DIR__ . '/conformance/operations.py', 'cases', $tmp . '/operations.json']);
check($checker->run() === 0, $checker->getOutput() . $checker->getErrorOutput());
echo $checker->getOutput();

$last = null;
foreach ([true, false] as $failed) {
    $job = new SyncJob($app, '{"job":"AppJob","data":{"commandName":"Refund","token":"sensitive"}}', 'redis', 'orders');
    event(new JobProcessing('redis', $job));
    DB::select('select 1');
    event($failed ? new JobFailed('redis', $job, new Exception('sensitive')) : new JobProcessed('redis', $job));
    [, $spans, $id] = capture($socket, false);
    check($id !== $last && Client::current() === null && $spans['Refund']->getKind() === 5
        && $spans['db.query']->getParentSpanId() === $spans['Refund']->getSpanId()
        && ($spans['Refund']->getStatus()?->getCode() === 2) === $failed, 'Worker attempt leaked into another job');
    $last = $id;
}

// Exercise normal PHP shutdown, including a client already started by a front controller.
foreach (['normal', 'existing', 'no-traces', 'disabled', 'unavailable'] as $mode) {
    $cgi = new Process(['php-cgi'], $tmp, array_merge($env, [
        'REDIRECT_STATUS' => '1', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/orders/123',
        'SCRIPT_FILENAME' => __DIR__ . '/web.php', 'SCRIPT_NAME' => '/index.php', 'EMBER_TEST_ROOT' => $tmp,
        'EMBER_TEST_EXISTING' => $mode === 'existing' ? 'yes' : 'no',
        'EMBER_ENABLED' => $mode === 'disabled' ? 'false' : 'true', 'EMBER_TRACES' => $mode === 'no-traces' ? 'false' : 'true',
        'EMBER_SOCKET' => $mode === 'unavailable' ? $tmp . '/missing.sock' : $path,
    ]));
    $cgi->mustRun();
    check(str_ends_with($cgi->getOutput(), "\r\n\r\nunchanged") && str_contains($cgi->getOutput(), 'Status: 202'),
        "Service response changed in $mode");
    if (in_array($mode, ['disabled', 'unavailable'], true)) {
        check(stream_socket_recvfrom($socket, 1) === false, 'Unexpected fallback transport');
    } else {
        [$event] = capture($socket, true, $mode !== 'no-traces');
        check($pairs($event) === [['method', 'GET'], ['route', '/orders/{order}']] && $event->getParts()[4]->getPairs()[1]->getValue() === '9',
            'CGI shutdown capture');
    }
}
printf("Laravel %s: discovery, HTTP, identity, spans, worker isolation and Artisan passed\n", $app->version());
