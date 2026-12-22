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
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\{ConnectionEstablished, QueryExecuted};
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Events\{ConnectionFailed, RequestSending, ResponseReceived};
use Illuminate\Http\Request;
use Illuminate\Queue\Events\{JobAttempted, JobExceptionOccurred, JobFailed, JobProcessed, JobProcessing, JobQueued, JobQueueing, JobTimedOut};
use Illuminate\Routing\Events\{PreparingResponse, RouteMatched, Routing};
use Illuminate\Support\Facades\Auth;
use Laravel\Octane\Events\{RequestReceived, RequestTerminated, WorkerErrorOccurred};
use Symfony\Component\HttpFoundation\Response;
use WeakMap;

/** A PHP process handles one unit at a time, as required by the agent's request signals. */
final class Instrumentation
{
    private ?Client $client = null;
    private ?Trace $trace = null;
    private ?Request $request = null;
    private ?array $server = null;
    private ?Response $response = null;
    private ?object $work = null;
    private bool $routing = false;
    private bool $matched = false;
    private bool $identified = false;
    private bool $guarded = false;
    private int $started = 0;
    /** @var WeakMap<Connection,true> */
    private WeakMap $connections;

    public function __construct(private Config $config, private bool $traces, private bool $principal)
    {
        $this->connections = new WeakMap();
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
        $on(RequestTerminated::class, function ($e): void {
            if ($this->server !== null && $e->request === $this->request) {
                // Octane's own routes never reach the HTTP kernel.
                if ($this->response === null) {
                    $this->handled($e->request, $e->response);
                }
                $this->close(false);
            }
        });
        $on(WorkerErrorOccurred::class, function (): void {
            if ($this->server !== null) {
                $this->close(true);
            }
        });
        if ($this->principal) {
            $on([Authenticated::class, Login::class], function ($e): void {
                if ($this->request !== null) {
                    $this->identify($e->user);
                }
            });
        }
        if (!$this->traces) {
            return;
        }
        $on(PreparingResponse::class, function ($e): void {
            if ($e->request === $this->request) {
                // Also dispatched with the rendered response of an exception.
                $this->trace?->endHandler($e->response instanceof Response && $e->response->getStatusCode() >= 500);
            }
        });
        $on(ConnectionEstablished::class, fn($e) => $this->watch($e->connection));
        $on(QueryExecuted::class, fn($e) => $this->trace?->query($e));
        $on(RequestSending::class, fn($e) => $this->trace?->sending($e->request));
        $on(ResponseReceived::class, fn($e) => $this->trace?->received($e->request, $e->response->failed()));
        $on(ConnectionFailed::class, fn($e) => $this->trace?->received($e->request, true));
        $on(JobQueueing::class, fn() => $this->trace?->queueing());
        $on(JobQueued::class, fn() => $this->trace?->queued());
        $on(JobProcessing::class, function ($e): void {
            if ($this->client === null) {
                $class = self::jobClass($e->job);
                $this->beginWork($e->job, $class, str_replace('\\', '.', $class), Span::KIND_CONSUMER);
            }
        });
        $on([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class, JobTimedOut::class, JobAttempted::class], function ($e): void {
            if ($this->work === $e->job) {
                $this->close(!$e instanceof JobProcessed);
            }
        });
        $on(CommandStarting::class, function ($e): void {
            // Worker loops have per-job scopes. Never instrument the sender or its scheduler.
            if (!preg_match('/^(?:ember:|horizon(?:$|:)|queue:(?:work|listen)$|octane:|schedule:|serve$)/', $e->command)) {
                $this->beginWork($e->input, 'artisan ' . $e->command, 'artisan:' . $e->command, Span::KIND_INTERNAL);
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
            // Runs before the client finishes, also when a fatal error, exit or timeout skipped the HTTP kernel.
            $this->closeAtShutdown();
        }
    }

    private function closeAtShutdown(): void
    {
        $this->guarded = true;
        register_shutdown_function(function (): void {
            $fatal = in_array(error_get_last()['type'] ?? 0,
                [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
            try {
                $this->close($fatal || http_response_code() >= 500);
            } catch (\Throwable) {
                // Never replace the service's own failure.
            }
        });
    }

    /** The declared class. Laravel's own wrappers name the listener, mailable, notification or event they carry. */
    private static function jobClass(Job $job): string
    {
        $class = $job->resolveQueuedJobClass() ?: 'queue.job';
        if (str_starts_with($class, 'Illuminate\\')) {
            // A closure's or custom display name can hold anything. A class name cannot.
            $wrapped = $job->resolveName();
            return is_string($wrapped) && class_exists($wrapped) ? $wrapped : $class;
        }
        return $class;
    }

    /** Observes statements as they start, so one that fails is not lost. */
    public function watch(Connection $connection): void
    {
        if (!$this->traces || isset($this->connections[$connection])) {
            return;
        }
        $this->connections[$connection] = true;
        $connection->beforeExecuting(function ($sql, $bindings, $connection): void {
            try {
                $this->trace?->querying($sql, $connection);
            } catch (\Throwable) {
                // The statement runs regardless.
            }
        });
    }

    private function identify(object $user): void
    {
        $id = $user->getAuthIdentifier();
        if (is_int($id) || is_string($id)) {
            \ember_set_principal((string) $id);
            $this->identified = true;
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
        // Characters outside the http.route alphabet, as in /@{user}, are part of the declaration, not of the request.
        $route = preg_replace('~[^A-Za-z0-9_./{}:*$\[\]-]~', '_', str_replace('?}', '}', $event->route->uri()));
        $route = '/' . ltrim($route, '/');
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
        $this->response = $response;
        if ($this->routing && !$this->matched) {
            $this->client->setRoute('');
        }
        // Token and custom guards authenticate without an event. Read only a user the service already resolved.
        if ($this->principal && !$this->identified && Auth::hasResolvedGuards() && Auth::guard()->hasUser()) {
            $this->identify(Auth::guard()->user());
        }
        $this->trace?->end($response->getStatusCode() >= 500);
    }

    private function beginWork(object $work, string $name, string $job, int $kind): void
    {
        if ($this->scope()) {
            $this->work = $work;
            if (!$this->guarded) {
                $this->closeAtShutdown();
            }
            // The end of a long name is its most specific part.
            $job = substr(preg_replace('~[^A-Za-z0-9_./{}:*$\[\]-]~', '_', $job), -128);
            $tracer = $this->client->tracer('ember.laravel');
            $this->trace = new Trace($tracer, $tracer->startSpan($name, $kind, ['ember.job' => $job]));
        }
    }

    private function close(bool $error): void
    {
        try {
            $this->trace?->close($error);
            if ($this->server !== null) {
                // Without a response Octane answers with its own error page.
                $content = $this->response?->getContent();
                $size = is_string($content) ? strlen($content)
                    : max(0, (int) $this->response?->headers->get('Content-Length'));
                $this->client->finishHttp($this->server, $this->request->getContent(),
                    $this->response?->getStatusCode() ?? 500, $size);
            }
        } finally {
            if ($this->server !== null || $this->work !== null) {
                $this->client->finish();
            }
            $this->client = $this->trace = $this->request = $this->server = $this->response = $this->work = null;
            $this->routing = $this->matched = $this->identified = false;
        }
    }
}
