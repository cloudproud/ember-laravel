<?php

declare(strict_types=1);

use Ember\Client;
use Ember\Config;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$dir = getenv('EMBER_TEST_ROOT');
require $dir . '/vendor/autoload.php';
if (getenv('EMBER_TEST_EXISTING') === 'yes') {
    (new Client(new Config(socket: getenv('EMBER_SOCKET'))))->start();
}
$app = Application::configure($dir)->withMiddleware()->withExceptions()->create();
$app->booted(static function (): void {
    Route::get('/orders/{order}', static fn() => response('unchanged', 202));
});
$app->handleRequest(Request::capture());
