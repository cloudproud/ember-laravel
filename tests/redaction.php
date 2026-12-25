<?php

// One request and one job through Laravel, the PHP queue and ember:drain, read back from the evidence Ember receives.
declare(strict_types=1);

use Ember\V1\Event;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\{JobProcessed, JobProcessing};
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\{DB, Http, Route};
use Laravel\Octane\ApplicationGateway;
use Opentelemetry\Proto\Trace\V1\ResourceSpans;

$tmp = $argv[1];
$loader = require $tmp . '/vendor/autoload.php';
$loader->addPsr4('', $tmp . '/proto');
$loader->addPsr4('Ember\\V1\\', $tmp . '/proto/Ember/V1');
// The SDK's loopback edge API, which can open what a producer sealed.
require $tmp . '/vendor/cloudproud/ember.php/tests/support.php';

$edge = new Edge();
$queue = $tmp . '/redaction-queue';
$identity = $tmp . '/identity.key';
$key = bin2hex(random_bytes(32));
mkdir($queue, 0700);
file_put_contents($identity, $key);
putenv('EMBER_WORKER_KEY_FILE=' . $edge->keyFile);
foreach (['EMBER_ENABLED' => 'true', 'EMBER_DRIVER' => 'php', 'EMBER_QUEUE_PATH' => $queue, 'EMBER_NODE' => 'shop',
    'EMBER_PRINCIPAL' => 'true', 'EMBER_REDACT' => 'query.*, !query.limit, body.payment.value, span.server.address',
    'EMBER_IDENTITY_KEY_FILE' => $identity, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'LOG_CHANNEL' => 'stderr', 'CACHE_STORE' => 'array'] as $name => $value) {
    $_ENV[$name] = $value;
}
$app = Application::configure($tmp)->withMiddleware()->withExceptions()->create();
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
restore_exception_handler(); // Laravel's renders a failed check and exits 0.
check($kernel->call('ember:install') === 0, 'The queue was not prepared');

Route::post('orders/{order}', static function () {
    event(new Authenticated('web', new GenericUser(['id' => 42])));
    DB::select('SELECT ? AS note', ['hunter-binding']);
    Http::fake(['*' => Http::response('hunter-response')]);
    Http::withToken('hunter-bearer')->post('https://user:hunter-url@pay.test/hunter-path?key=hunter-query', ['pin' => 'hunter-body']);
    return response('hunter-output', 201);
});
$body = ['user' => ['email' => 'ann@shop.test', 'password' => 'hunter-password', 'cards' => [['token' => ['value' => 'hunter-token']], ['value' => 'blue']]],
    'credential' => ['value' => 'hunter-credential'], 'payment' => ['value' => 'hunter-payment', 'kind' => 'card'], 'value' => 'green',
    'dsn' => 'mysql://shop:hunter-dsn@db.test/shop', 'settings' => '{"client_secret":"hunter-json","color":"red"}'];
$request = Request::create('/orders/7?q=hunter-search&limit=25', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer hunter-authorization', 'HTTP_COOKIE' => 'laravel_session=hunter-cookie',
    'HTTP_X_XSRF_TOKEN' => 'hunter-xsrf', 'HTTP_X_API_KEY' => 'hunter-key', 'HTTP_X_TENANT' => 'north',
    'HTTP_REFERER' => 'https://shop.test/verify?signature=hunter-referer&page=2'],
    json_encode($body, JSON_THROW_ON_ERROR));
$gateway = new ApplicationGateway($app, clone $app);
$response = $gateway->handle($request);
check($response->getStatusCode() === 201 && $response->getContent() === 'hunter-output', 'Redaction changed the response');
$gateway->terminate($request, $response);
$job = new SyncJob($app, '{"job":"AppJob","data":{"commandName":"Refund","note":"hunter-payload"}}', 'redis', 'orders');
event(new JobProcessing('redis', $job));
event(new JobProcessed('redis', $job));

check($kernel->call('ember:drain') === 0, 'Nothing was delivered: ' . $kernel->output());
$evidence = $edge->evidence(6);
check(count($evidence) === 6, 'Expected an event, four request spans and a job span, got ' . count($evidence));
check(!str_contains(implode('', $evidence), 'hunter'), 'A secret left the application');

$event = $spans = null;
foreach ($evidence as $bytes) {
    if (str_contains($bytes, 'x-tenant')) {
        $event = new Event();
        $event->mergeFromString($bytes);
        continue;
    }
    $resource = new ResourceSpans();
    $resource->mergeFromString($bytes);
    $span = $resource->getScopeSpans()[0]->getSpans()[0];
    foreach ($span->getAttributes() as $attribute) {
        $spans[$span->getName()][$attribute->getKey()] = $attribute->getValue()->getStringValue();
    }
    $spans[$span->getName()] ??= [];
}
check($event !== null && $event->getPrincipal() === hash_hmac('sha256', 'user:42', $key), 'The principal is not a keyed hash');
check([...array_map(static fn($pair) => $pair->getValue(), iterator_to_array($event->getOperation()))] === ['POST', '/orders/{order}'], 'Operation');
$pairs = [];
foreach ($event->getParts() as $part) {
    foreach ($part->getPairs() as $pair) {
        $pairs[$part->getName() . '.' . $pair->getKey()] = $pair->getValue();
    }
}
foreach (['path.uri' => '/orders/7', 'query.q' => '[redacted]', 'query.limit' => '25', 'header.x-xsrf-token' => '[redacted]',
    'header.x-api-key' => '[redacted]', 'header.x-tenant' => 'north',
    'header.referer' => 'https://shop.test/verify?signature=[redacted]&page=2', 'header.content-type' => 'application/json',
    'response.status' => '201'] as $name => $value) {
    check($pairs[$name] === $value, "$name: " . $pairs[$name]);
}
$body['user']['password'] = $body['user']['cards'][0]['token']['value'] = $body['credential']['value'] = $body['payment']['value'] = '[redacted]';
$body['dsn'] = 'mysql://shop:[redacted]@db.test/shop';
$body['settings'] = '{"client_secret":"[redacted]","color":"red"}';
check(json_decode($event->getParts()[3]->getData(), true) === $body, 'Body: ' . $event->getParts()[3]->getData());
check($spans['POST /orders/{order}'] === ['http.request.method' => 'POST', 'http.route' => '/orders/{order}']
    && $spans['db.query'] === ['db.system.name' => 'sqlite', 'db.operation.name' => 'SELECT']
    && $spans['http.client'] === ['http.request.method' => 'POST', 'url.scheme' => 'https', 'server.address' => '[redacted]']
    && $spans['Refund'] === ['ember.job' => 'Refund'], 'Spans: ' . json_encode($spans));
// Laravel's password reset link holds its token in the path, which needs a rule. A signed URL's signature needs none.
config(['ember.redact' => 'path.uri']);
Route::get('reset-password/{token}', static fn() => 'form');
$request = Request::create('/reset-password/hunter-reset?expires=1700000000&signature=hunter-signature&color=blue');
$gateway = new ApplicationGateway($app, clone $app);
$gateway->terminate($request, $gateway->handle($request));
check($kernel->call('ember:drain') === 0, 'Nothing was delivered: ' . $kernel->output());
$evidence = implode('', $edge->evidence(3));
check(!str_contains($evidence, 'hunter') && str_contains($evidence, 'GET /reset-password/{token}')
    && str_contains($evidence, '1700000000') && str_contains($evidence, 'blue'), 'Secrets in links');
printf("Laravel %s: redaction of delivered requests, spans and jobs passed\n", $app->version());
