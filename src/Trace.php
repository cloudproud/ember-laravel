<?php

declare(strict_types=1);

namespace Ember\Laravel;

use Ember\Span;
use Ember\Tracer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use WeakMap;

/** One invocation. Never retain SQL, bindings, HTTP bodies, URLs, job payloads or command arguments. */
final class Trace
{
    private int $remaining = 127; // Projection permits 128 spans including the root.
    private ?Span $handler = null;
    /** @var WeakMap<Request,Span> */
    private WeakMap $pending;

    public function __construct(private Tracer $tracer, private Span $root)
    {
        $this->pending = new WeakMap();
    }

    public function route(string $action): void
    {
        if ($this->remaining > 0) {
            $this->remaining--;
            $this->handler = $this->tracer->startSpan($action, parent: $this->root);
        }
    }

    public function endHandler(): void
    {
        $this->handler?->end();
        $this->handler = null;
    }

    public function query(QueryExecuted $event): void
    {
        if ($this->remaining === 0) {
            return;
        }
        $this->remaining--;
        $attributes = ['db.system.name' => $event->connection->getDriverName()];
        if (preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE|MERGE|CREATE|ALTER|DROP)\b/i', substr($event->sql, 0, 64), $m)) {
            $attributes['db.operation.name'] = strtoupper($m[1]);
        }
        $end = Tracer::now();
        $start = $end - (int) (max(0, $event->time ?? 0) * 1_000_000);
        $this->tracer->startSpan('db.query', Span::KIND_CLIENT, $attributes, $this->handler ?? $this->root, $start)->end($end);
    }

    public function sending(Request $request): void
    {
        if ($this->remaining === 0) {
            return;
        }
        $this->remaining--;
        $method = strtoupper($request->method());
        if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'CONNECT'], true)) {
            $method = '_OTHER';
        }
        $this->pending[$request] = $this->tracer->startSpan('http.client', Span::KIND_CLIENT,
            ['http.request.method' => $method], $this->handler ?? $this->root);
    }

    public function received(Request $request, bool $error): void
    {
        if (isset($this->pending[$request])) {
            $span = $this->pending[$request];
            unset($this->pending[$request]);
            if ($error) {
                $span->setStatus(Span::STATUS_ERROR);
            }
            $span->end();
        }
    }

    public function end(bool $error): void
    {
        $this->endHandler();
        if ($error) {
            $this->root->setStatus(Span::STATUS_ERROR);
        }
        $this->root->end();
    }
}
