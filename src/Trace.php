<?php

declare(strict_types=1);

namespace Ember\Laravel;

use Ember\Span;
use Ember\Tracer;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Psr\Http\Message\RequestInterface;
use WeakMap;

/**
 * One invocation. Never retain SQL, bindings, HTTP bodies, URLs, job payloads or command arguments.
 * Of a database or HTTP server only the address, port and database name are recorded.
 */
final class Trace
{
    // Projection permits 128 spans including the root, and drops a larger trace whole. Leave some to the service.
    private int $remaining = 111;
    // Late writes say more about a request than its hundredth read.
    private const RESERVED = 32;
    private ?Span $handler = null;
    /** @var WeakMap<RequestInterface,Span> */
    private WeakMap $pending;
    /** @var list<?Span> */
    private array $publishing = [];
    /** @var array{array<string,string|int>,int}|null a statement that started and did not report success yet */
    private ?array $query = null;

    public function __construct(private Tracer $tracer, private Span $root)
    {
        $this->pending = new WeakMap();
    }

    public function route(string $action): void
    {
        $this->handler = $this->child($action, Span::KIND_INTERNAL);
    }

    public function endHandler(bool $error): void
    {
        $this->failQuery();
        self::finish($this->handler, $error);
        $this->handler = null;
    }

    /** Laravel has no event for a failed statement: one that starts and never executes failed. */
    public function querying(string $sql, Connection $connection): void
    {
        $this->failQuery();
        $this->query = [self::database($sql, $connection, null), Tracer::now()];
    }

    public function query(QueryExecuted $event): void
    {
        $this->query = null;
        $end = Tracer::now();
        $start = $end - (int) (max(0, $event->time ?? 0) * 1_000_000);
        $this->statement(self::database($event->sql, $event->connection, $event->readWriteType ?? null), $start)?->end($end);
    }

    public function sending(Request $request): void
    {
        $method = strtoupper($request->method());
        if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'CONNECT'], true)) {
            $method = '_OTHER';
        }
        $uri = $request->toPsrRequest()->getUri();
        $attributes = ['http.request.method' => $method, 'url.scheme' => $uri->getScheme(),
            'server.address' => trim($uri->getHost(), '[]')];
        if ($uri->getPort() !== null) {
            $attributes['server.port'] = $uri->getPort();
        }
        if ($span = $this->child('http.client', Span::KIND_CLIENT, $attributes)) {
            $this->pending[$request->toPsrRequest()] = $span;
        }
    }

    public function received(Request $request, bool $error): void
    {
        // Laravel wraps the PSR request again when a connection fails.
        $key = $request->toPsrRequest();
        if (isset($this->pending[$key])) {
            $span = $this->pending[$key];
            unset($this->pending[$key]);
            self::finish($span, $error);
        }
    }

    public function queueing(): void
    {
        $this->publishing[] = $this->child('queue.publish', Span::KIND_PRODUCER);
    }

    public function queued(): void
    {
        self::finish(array_pop($this->publishing), false);
    }

    /** The response is ready. Spans of a streamed body or of work after the response can still follow. */
    public function end(bool $error): void
    {
        $this->endHandler($error);
        self::finish($this->root, $error);
    }

    public function close(bool $error): void
    {
        $this->end($error);
        foreach ($this->pending as $span) {
            self::finish($span, $error);
        }
        foreach ($this->publishing as $span) {
            self::finish($span, true);
        }
    }

    private static function finish(?Span $span, bool $error): void
    {
        if ($error) {
            $span?->setStatus(Span::STATUS_ERROR);
        }
        $span?->end();
    }

    /** @param array<string,string|int> $attributes */
    private function child(string $name, int $kind, array $attributes = [], ?int $start = null): ?Span
    {
        if ($this->remaining === 0) {
            return null;
        }
        $this->remaining--;
        return $this->tracer->startSpan($name, $kind, $attributes, $this->handler ?? $this->root, $start);
    }

    /** @param array<string,string|int> $attributes */
    private function statement(array $attributes, int $start): ?Span
    {
        if ($this->remaining <= self::RESERVED && ($attributes['db.operation.name'] ?? '') === 'SELECT') {
            return null;
        }
        return $this->child('db.query', Span::KIND_CLIENT, $attributes, $start);
    }

    private function failQuery(): void
    {
        if ($this->query !== null) {
            [$attributes, $start] = $this->query;
            $this->query = null;
            // When it failed is unknown: claim no duration.
            $this->statement($attributes, $start)?->setStatus(Span::STATUS_ERROR)->end($start);
        }
    }

    /** @return array<string,string|int> */
    private static function database(string $sql, Connection $connection, ?string $type): array
    {
        $config = $connection->getConfig();
        $driver = $connection->getDriverName();
        $attributes = ['db.system.name' => match ($driver) {
            'pgsql' => 'postgresql',
            'sqlsrv' => 'microsoft.sql_server',
            default => $driver,
        }];
        if (preg_match('/^[\s(]*(SELECT|INSERT|UPDATE|DELETE|REPLACE|MERGE|CREATE|ALTER|DROP)\b/i', substr($sql, 0, 64), $m)) {
            $attributes['db.operation.name'] = strtoupper($m[1]);
        }
        if ($driver === 'sqlite') {
            return $attributes;
        }
        $database = (string) ($config['connect_via_database'] ?? $config['database'] ?? '');
        if ($database !== '') {
            $attributes['db.namespace'] = $database;
        }
        // The configuration names the write server. Which replica or host of a list Laravel chose is not exposed.
        $host = (array) ($config['host'] ?? []);
        if (count($host) !== 1 || ($type !== 'write' && $connection->getRawReadPdo() !== null)) {
            return $attributes;
        }
        $host = (string) reset($host);
        $mysql = $driver === 'mysql' || $driver === 'mariadb';
        $socket = $mysql ? (string) ($config['unix_socket'] ?? '') : '';
        if ($mysql && $socket === '' && strcasecmp($host, 'localhost') === 0) {
            // PDO never uses TCP for this name.
            $socket = ini_get('pdo_mysql.default_socket') ?: '/tmp/mysql.sock';
        }
        if ($socket !== '') {
            $attributes['server.address'] = $socket;
        } elseif ($host !== '') {
            $attributes['server.address'] = trim($host, '[]');
            $port = (int) ($config['connect_via_port'] ?? $config['port'] ?? 0);
            if ($port > 0) {
                $attributes['server.port'] = $port;
            }
        }
        return $attributes;
    }
}
