<?php

declare(strict_types=1);

namespace Ember\Laravel;

use Ember\Client;
use Ember\Config;
use Ember\Span;
use Ember\Tracer;
use Illuminate\Auth\Events\{Authenticated, Login};
use Illuminate\Console\Events\{CommandFinished, CommandStarting};
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Events\{ConnectionFailed, RequestSending, ResponseReceived};
use Illuminate\Http\Request;
use Illuminate\Queue\Events\{JobAttempted, JobExceptionOccurred, JobFailed, JobProcessed, JobProcessing};
use Illuminate\Routing\Events\{PreparingResponse, RouteMatched, Routing};
use Laravel\Octane\Events\{RequestReceived, RequestTerminated, WorkerErrorOccurred};
use Symfony\Component\HttpFoundation\Response;

/** A PHP process handles one unit at a time, as required by the agent's request signals. */
final class Instrumentation
{
    private ?Client $client = null;
    private ?Trace $trace = null;
    private ?Request $request = null;
    private ?array $server = null;
    private ?object $work = null;
    private bool $routing = false;
    private bool $matched = false;
    private int $started = 0;

    public function __construct(private Config $config, private bool $traces, private bool $principal)
    {
    }

    public function listen(Dispatcher $events): void
    {
        $on = static function (string|array $names, callable $capture) use ($events): void {
            $events->listen($names, static function ($event) use ($capture): void {
                try {
                    $capture($event);
                } catch (\Throwable) {
                    // A failed observation must not break event dispatch or change the service's response.
                }
            });
        };
        $on(Routing::class, function ($e): void {
            if ($e->request === $this->request) {
                $this->routing = true;
            }
        });
        $on(RouteMatched::class, $this->route(...));
        $on(RequestHandled::class, fn($e) => $this->handled($e->request, $e->response));
        $on(RequestReceived::class, fn($e) => $this->octane($e->request));
        $on(RequestTerminated::class, fn($e) => $this->handled($e->request, $e->response));
        $on(WorkerErrorOccurred::class, function (): void {
            if ($this->server !== null) {
                $this->close(true);
            }
        });
        if ($this->principal) {
            $on([Authenticated::class, Login::class], function ($e): void {
                if ($this->request !== null) {
                    $id = $e->user->getAuthIdentifier();
                    if (is_int($id) || is_string($id)) {
                        \ember_set_principal((string) $id);
                    }
                }
            });
        }
        if (!$this->traces) {
            return;
        }
        $on(PreparingResponse::class, function ($e): void {
            if ($e->request === $this->request) {
                $this->trace?->endHandler();
            }
        });
        $on(QueryExecuted::class, fn($e) => $this->trace?->query($e));
        $on(RequestSending::class, fn($e) => $this->trace?->sending($e->request));
        $on(ResponseReceived::class, fn($e) => $this->trace?->received($e->request, $e->response->failed()));
        $on(ConnectionFailed::class, fn($e) => $this->trace?->received($e->request, true));
        $on(JobProcessing::class, function ($e): void {
            if ($this->client === null) {
                $this->beginWork($e->job, $e->job->resolveQueuedJobClass() ?: 'queue.job', Span::KIND_CONSUMER);
            }
        });
        $on([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class, JobAttempted::class], function ($e): void {
            if ($this->work === $e->job) {
                $this->close(!$e instanceof JobProcessed);
            }
        });
        $on(CommandStarting::class, function ($e): void {
            // Worker loops have per-job scopes. Never instrument the sender or its scheduler.
            if (!preg_match('/^(?:ember:|horizon(?:$|:)|queue:(?:work|listen)$|octane:|schedule:|serve$)/', $e->command)) {
                $this->beginWork($e->input, 'artisan ' . $e->command, Span::KIND_INTERNAL);
            }
        });
        $on(CommandFinished::class, function ($e): void {
            if ($this->work === $e->input) {
                $this->close($e->exitCode !== 0);
            }
        });
    }

    /** Ordinary PHP: the SDK (or extension) owns shutdown and byte counting, including streamed output. */
    public function startWeb(Request $request): void
    {
        if (Client::current() === null) {
            (new Client($this->config))->start();
        }
        $this->client = Client::current();
        if ($this->client !== null) {
            $this->request = $request;
            $this->started = Tracer::now();
        }
    }

    private function scope(): bool
    {
        if ($this->client !== null || Client::current() !== null) {
            return false;
        }
        $client = new Client($this->config);
        $client->startScope();
        $this->client = Client::current();
        return $this->client === $client;
    }

    private function octane(Request $request): void
    {
        if ($this->server !== null) {
            $this->close(true);
        }
        if ($this->scope()) {
            $this->request = $request;
            $this->started = Tracer::now();
            $this->server = $request->server->all();
            $this->server['REQUEST_TIME_FLOAT'] ??= microtime(true);
            $this->server['SCRIPT_NAME'] = '/index.php';
        }
    }

    private function route(RouteMatched $event): void
    {
        if ($event->request !== $this->request || $this->matched) {
            return;
        }
        $this->matched = true;
        $route = '/' . ltrim(str_replace('?}', '}', $event->route->uri()), '/');
        if (!$this->client->setRoute($route) || !$this->traces) {
            return;
        }
        $method = $event->request->getRealMethod();
        if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'CONNECT'], true)) {
            return;
        }
        $tracer = $this->client->tracer('ember.laravel');
        $root = $tracer->startSpan("$method $route", Span::KIND_SERVER,
            ['http.request.method' => $method, 'http.route' => $route], start: $this->started);
        $this->trace = new Trace($tracer, $root);
        $this->trace->route($event->route->getActionName());
    }

    private function handled(Request $request, Response $response): void
    {
        if ($request !== $this->request) {
            return;
        }
        if ($this->routing && !$this->matched) {
            $this->client->setRoute('');
        }
        $this->close($response->getStatusCode() >= 500, $response);
    }

    private function beginWork(object $work, string $name, int $kind): void
    {
        if ($this->scope()) {
            $this->work = $work;
            $tracer = $this->client->tracer('ember.laravel');
            $this->trace = new Trace($tracer, $tracer->startSpan($name, $kind));
        }
    }

    private function close(bool $error, ?Response $response = null): void
    {
        try {
            $this->trace?->end($error);
            if ($this->server !== null && $response !== null) {
                $content = $response->getContent();
                $size = is_string($content) ? strlen($content) : max(0, (int) $response->headers->get('Content-Length'));
                $this->client->finishHttp($this->server, $this->request->getContent(), $response->getStatusCode(), $size);
            }
        } finally {
            if ($this->server !== null || $this->work !== null) {
                $this->client->finish();
            }
            $this->client = $this->trace = $this->request = $this->server = $this->work = null;
            $this->routing = $this->matched = false;
        }
    }
}
