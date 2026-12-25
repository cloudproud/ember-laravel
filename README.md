# Ember for Laravel

Laravel 12 and 13 on PHP 8.2+ (subject to Laravel's own minimum). The provider adds route templates, optional
principal IDs and spans to the Ember PHP SDK. It does not replace the PHP extension or database sensors.

## Install

From your Laravel project, register both public Git repositories. Composer only reads repository settings
from the root project. You need Git and Composer, but no GitHub account or SSH key.

```sh
composer config repositories.ember git https://github.com/cloudproud/ember.php.git
composer config repositories.ember.laravel git https://github.com/cloudproud/ember.laravel.git
composer require cloudproud/ember.laravel:0.6.0
```

Composer installs the [Ember PHP SDK](https://github.com/cloudproud/ember.php) as a dependency.
Laravel discovers `Ember\Laravel\EmberServiceProvider`
automatically. Register it manually in `bootstrap/providers.php` only if you disabled discovery. Optionally
publish `config/ember.php` with `php artisan vendor:publish --tag=ember-config`. Rebuild cached configuration
after changes and restart long-lived workers. Capture is off until `EMBER_ENABLED=true`.

## Pure PHP

For low traffic, use 64-bit PHP with sodium and a private local queue. The worker also needs curl, OpenSSL,
ctype and mbstring; on PHP 8.2–8.4 run `composer require 'phpseclib/phpseclib:^3.0.49'`. In `.env`:

```dotenv
EMBER_ENABLED=true
EMBER_DRIVER=php
EMBER_QUEUE_PATH=/var/lib/ember/shop
EMBER_NODE=shop
```

Use a new empty directory owned by the account running PHP and the scheduler, outside the web root and backups.
Place a service-scoped enrollment connection key outside the web root, accessible to the worker. Set its path
only in the worker environment, never in Laravel's `.env`, a command argument or cached configuration:

```sh
mkdir -m 700 /var/lib/ember/shop
export EMBER_WORKER_KEY_FILE=/etc/ember/shop.key
php artisan ember:install
php artisan ember:status
php artisan ember:drain
```

`ember:install` prepares the local queue offline; it does not overwrite another identity. Run `ember:drain` every
minute with that worker environment, **or** set `EMBER_SCHEDULE_DRAIN=true` and pass the environment to Laravel's
existing scheduler. Use a dedicated scheduler account/environment if other scheduled commands are not trusted.
One invocation attempts one batch. `ember:status` reports the CLI configuration and last known acknowledgement,
not web-process health. Send a request to a matched route, drain, then check receipt on the service node.
The PHP SDK's queue limits apply: 256 submissions, 15-minute expiry on drain, no retry of consumed losses.

To send to a different edge API than the one in the connection key, set `EMBER_API_URL` (config key `api_url`),
e.g. `EMBER_API_URL=https://edge.example.com`, for the PHP worker and the native sender. It follows the key URL's
rules (http or https, loopback-only plain HTTP); an invalid value stops the worker or sender from starting. Empty
uses the key's URL. With `EMBER_DRIVER=ini` a non-empty `api_url` replaces the `ember.api_url` ini setting.

## Redact values

Values you name are replaced by `[redacted]` before anything is hashed, sealed or sent. Names, counts and sizes stay.

| | `.env` | `config/ember.php` |
|---|---|---|
| rules | `EMBER_REDACT` | `redact` |
| identity key | `EMBER_IDENTITY_KEY_FILE` | `identity_key_file` |

```dotenv
EMBER_REDACT="query.*, !query.limit, header.referer, body.**.email"
EMBER_IDENTITY_KEY_FILE=/etc/ember/identity.key
```

Rules name values by path. `!` keeps what a rule matches and the last matching rule wins.

**Without any rule**, values under secret names such as `password`, `_token`, `credential`, `api_key` or `signature`
stay out of the sealed evidence, and so does everything in a field of that name. So do secrets the SDK recognizes
inside other values: passwords in URLs and connection strings, `token=…` in a URL or query, and secret fields of JSON
in a string. Add rules for what has no telling name:

| Secret | Rule |
|---|---|
| a token in the path, as in `/reset-password/{token}` | `path.uri` |
| a field with a general name, only where it is secret | `body.payment.value`, `body.**.pin.value` |
| free text that can quote a secret | `body.message` |

A field called `value` is ordinary data, so Ember keeps it unless a rule or a secret name around it says otherwise:
`{"token": {"value": "…"}}` needs no rule. Rules apply before Ember learns, so it no longer sees changes in what they
hide. `path.uri` hides every requested path; the route template stays.

The identity key is a file with 32 to 1,024 bytes of secret text; principals, client addresses and actors then leave
as keyed hashes only you can recompute. The [PHP SDK](https://github.com/cloudproud/ember.php#redact-values)
describes the rules and the hashes in full.

They apply to `EMBER_DRIVER=php`, where `ember:drain` needs them in its environment and access to the key file,
and to `EMBER_DRIVER=native`, which needs the native library of SDK 0.9.0 or later. With `EMBER_DRIVER=ini` they
replace the ini settings `ember.redact` and `ember.identity_key_file`. The host agent and `ember.so` ignore
them: set the rules in the agent. `ember:status` shows which settings are present and warns when they are ignored.
Invalid settings stop delivery, not your application: `ember:drain` reports the `reason` `redaction`.

## Existing installations and other drivers

- `EMBER_DRIVER=ini` (default): use the PHP SDK's `php.ini` settings. An existing auto-prepended SDK client is
  reused. With `ember.so`, the extension owns HTTP capture and delivery; use the matching extension build for
  route-aware HTTP operations. The provider cannot disable native capture. Keep operator-managed early capture
  for requests that never bootstrap Laravel.
- `EMBER_DRIVER=agent`: point `EMBER_SOCKET` at the local datagram socket (default `/run/ember/ember.sock`).
- `EMBER_DRIVER=native`: set `EMBER_KEY_FILE`, `EMBER_NODE` and optionally `EMBER_NATIVE_LIBRARY`. Requires the
  matching standalone library and FFI. Unlike the PHP worker, the native sender needs access to its key in the
  service process. Incomplete explicit driver settings disable capture rather than selecting another transport.

## What gets captured

The HTTP operation uses the wire method and declared route, e.g. `POST /orders/{order}/refund`. Optional parameters
use `{name}` and other characters outside `A-Za-z0-9_./{}:*$[]-` become `_`. The requested path remains a field. Router misses with a 404 or 405 are not learned; a matched
route returning 404 is ordinary traffic. This follows Ember's operation standard 1.0 with full capture. Invalid templates and requests outside routing retain PHP script mapping.
Set `EMBER_PRINCIPAL=true` to record the last authenticated identifier from Laravel's login/authentication events,
or the user a token or custom guard already resolved; this never overrides the operator's actor strategy. No guard is resolved on behalf of Ember.

By default a matched route produces a server span with route-action, query, queue-publish and Laravel HTTP client
spans, including failed ones and those of a streamed response or work after the response. Query spans carry the
driver, recognized verb, server address and database name, not SQL or bindings. A statement sent to a read replica
or one of several hosts has no address. Outgoing requests carry method, scheme, host and port, not path, query or
body. A request, job or command records at most 512 spans, 64 of them kept free of queries. Use
`EMBER_TRACES=false` when another integration already produces spans. Supply the active Ember client to the PHP
SDK's OpenTelemetry exporter and flush before the scope ends.

Sequential Octane requests, queue jobs (including Horizon) and Artisan commands use the Composer SDK **without
`ember.so` in the worker process**. PHP extension requests cannot be subdivided. Use one operation at a time
per process; concurrent coroutines are not supported. Octane uses buffered response size, or Content-Length
when available for streams. Nested synchronous work stays in its caller's scope. Worker loops, the scheduler and
Ember commands are not command spans. Ember learns each job and command as an activity of its own, with its queries,
HTTP calls and dispatches: `App.Jobs.SendInvoice` for a job class, `artisan:migrate` for a command. A queued
listener, mailable, notification or broadcast goes by its own class; queued closures share
`Illuminate.Queue.CallQueuedClosure`. A job run synchronously in a request belongs to the request. Closures the
scheduler calls in its own process are not recorded. Job payloads, exception messages and command arguments are not span attributes.

## Development

Use GNU Make, Composer, Git, curl, jq, protoc, and PHP CLI and CGI of the same version with curl, mbstring, XML,
sodium and PDO SQLite:

```sh
make lint test                             # the newest Laravel this PHP supports
make test-all                              # Laravel 12 and, on PHP 8.3 or later, 13
make test PHP_SDK_DIR=/path/to/ember.php   # with an unpublished PHP SDK
```

The tests install the package in a fresh application. They decode its spans with the
[Ember runtime](https://github.com/cloudproud/ember.runtime/releases) protos pinned by `runtime.version` and
`runtime.sha256`; update them with `make runtime-update VERSION=vX.Y.Z`, which needs Cosign.

Pull requests test the newest Laravel. Pushes to `main` and version tags test both. Pushing a `vX.Y.Z` tag creates
the GitHub release once the tests pass.
