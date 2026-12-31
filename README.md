# mothtrap-php

The PHP SDK of [Mothtrap](https://mothtrap.amedina.me), a self-hosted error tracker. It sends the errors and the log messages of a PHP app to your Mothtrap server.

[Packagist](https://packagist.org/packages/mothtrap/mothtrap-php) · [Mothtrap server](https://github.com/amedina068/mothtrap) · [Website](https://mothtrap.amedina.me) · [CLI](https://github.com/amedina068/mothtrap-cli) · [Protocol](https://github.com/amedina068/mothtrap-protocol) · Other SDKs: [Laravel](https://github.com/amedina068/mothtrap-laravel), [JavaScript](https://github.com/amedina068/mothtrap-js), [Python](https://github.com/amedina068/mothtrap-python), [Rust](https://github.com/amedina068/mothtrap-rust), [Go](https://github.com/amedina068/mothtrap-go)

For a Laravel app, install [`mothtrap/mothtrap-laravel`](https://github.com/amedina068/mothtrap-laravel) instead.

## Install

```sh
composer require mothtrap/mothtrap-php
```

## Quick start

1. In Mothtrap, open the **Keys** page of the project and copy the server key (`mts_...`). Mothtrap shows a server key one time. If you do not have the key, click **Rotate** to get a new one. The old key then stops.
2. Start the SDK as early as possible, for example in `public/index.php`:

```php
use Mothtrap\Mothtrap;

require __DIR__.'/../vendor/autoload.php';

Mothtrap::init([
    'url' => 'https://errors.example.com',
    'key' => getenv('MOTHTRAP_KEY'),
    'environment' => 'production',
]);
```

CAUTION: The server key is a secret. Keep it out of git and out of the front end.

The SDK also reads `MOTHTRAP_URL` and `MOTHTRAP_KEY` from the environment. It does not load a `.env` file.

The SDK now sends uncaught exceptions and fatal errors. PHP warnings become breadcrumbs. The exception handler that your app had before `init()` still runs.

## Make sure that it works

Put this code in `mothtrap-test.php`, in the root of the project. Then run `php mothtrap-test.php`:

```php
<?php

use Mothtrap\Mothtrap;

require __DIR__.'/vendor/autoload.php';

Mothtrap::init(['url' => 'https://errors.example.com', 'key' => 'mts_...']);
Mothtrap::captureMessage('Mothtrap works');

foreach (Mothtrap::flush() as $result) {
    echo $result->ok() ? 'The server accepted the event.' : "Error: {$result->status} {$result->code}", "\n";
}
```

The message is in the issues of the project after some seconds. If it is not there, read [Troubleshooting](#troubleshooting). A new key works after about 10 seconds.

## Identify the user

Call `setUser()` after the login check of your app:

```php
use Mothtrap\Mothtrap;

Mothtrap::setUser([
    'id' => $user->id,
    'username' => $user->username,
]);
```

- Your app decides. Each field that you give goes out: `id`, `username`, `email`, `name`, `ip_address`, and your own fields, for example `plan`. No other option is necessary.
- Passwords, tokens, API keys, card numbers and other credentials become `[Filtered]`.
- An object, for example an Eloquent model, gives only its id. To send more, give an array.
- `Mothtrap::setUser(null)` removes the user.
- In a web request, the SDK adds the IP address of the visitor. If you give an `ip_address`, your address stays.

## Send events

```php
use Mothtrap\Level;
use Mothtrap\Mothtrap;
use Mothtrap\Scope;

try {
    $payments->charge($order);
} catch (\Throwable $exception) {
    Mothtrap::captureException($exception);
}

// Mothtrap groups the events of one template in one issue.
Mothtrap::captureMessage('Order {order} failed', Level::Warning, ['order' => $order->id]);

Mothtrap::addBreadcrumb('Cart loaded', 'app');
Mothtrap::setTag('tenant', 'acme');

// These changes apply only to the events in the callback.
Mothtrap::withScope(function (Scope $scope): void {
    $scope->setFingerprint(['payments', '{{ default }}']);
    Mothtrap::captureMessage('The payment provider is slow', Level::Warning);
});
```

| Method | Effect |
|---|---|
| `init(array $options): Client` | Makes the global client. |
| `captureException(Throwable $e): ?string` | Sends an exception and returns the event id. A second capture of the same object does nothing. |
| `captureMessage(string $message, Level\|string $level = Level::Info, array $params = []): ?string` | Sends a message. |
| `captureEvent(array $event): ?string` | Sends an event in the shape of the protocol. The event must have a `message` or `exceptions`. |
| `addBreadcrumb(string $message, string $category, string $type, Level $level, array $data)` | Adds a breadcrumb. |
| `setUser()`, `setTag()`, `setContext()`, `setExtra()` | Change the scope of the next events. See [Identify the user](#identify-the-user). |
| `configureScope(callable $callback)` | Changes the scope with a callback. |
| `withScope(callable $callback)` | Changes a copy of the scope, in the callback only. |
| `flush(): array` | Sends the buffered events now. Returns one `SendResult` for each request. |
| `deploy(Deploy $deploy): DeployResult` | Sends a deploy. See [Deploys](https://github.com/amedina068/mothtrap-php/blob/main/docs/deploys.md). |

All the methods are static methods of `Mothtrap\Mothtrap`. They do nothing before `init()`, and they never throw into the app.

### Apps with their own error handler

If your app calls `set_error_handler()` before `init()`, the SDK installs no error handler. Exceptions and fatal errors still make events, but PHP warnings make no breadcrumb and no event. To use both handlers, set `error_types` to the types of your handler:

```php
use Mothtrap\Mothtrap;

set_error_handler($handler, E_WARNING | E_USER_ERROR);

Mothtrap::init(['error_types' => E_WARNING | E_USER_ERROR]);
```

CAUTION: Do not set `error_types` to more types than your handler has. The SDK calls your handler for each type in `error_types`. If the handler throws, the request stops.

Call `set_exception_handler()` before `init()`. A later call replaces the handler of the SDK, and uncaught exceptions then make no event.

### Workers and daemons

The SDK has no timer. Call `flush()` when a daemon is idle, or its last events wait in the buffer until the process ends:

```php
use Mothtrap\Mothtrap;

while (true) {
    $message = $queue->next(timeout: 5);
    if ($message === null) {
        Mothtrap::flush();

        continue;
    }
    $handler->handle($message);
}
```

In a FrankenPHP worker with no Octane, call `flush()` and `reset()` after each request. Without them, the events wait in the buffer, and the next request has the user of this request:

```php
use Mothtrap\Mothtrap;

$client = Mothtrap::init();

$handler = static function () use ($app): void {
    try {
        $app();
    } catch (\Throwable $exception) {
        Mothtrap::captureException($exception);
        http_response_code(500);
    }
};

while (frankenphp_handle_request($handler)) {
    $client->flush();
    $client->reset();
}
```

CAUTION: Do not use the SDK for requests that run at the same time in one process, for example with Swoole or Fibers. These requests share the user and the tags, so an event can have the data of another user.

[Sending](https://github.com/amedina068/mothtrap-php/blob/main/docs/sending.md) describes PHP sessions, forks and queue integrations.

## Options

Give the options to `init()`. An unknown option throws an `InvalidArgumentException`.

| Option | Default | Effect |
|---|---|---|
| `url` | `MOTHTRAP_URL` | The base URL of the Mothtrap server. See [HTTPS and internal hosts](#https-and-internal-hosts). |
| `key` | `MOTHTRAP_KEY` | The server key of the project. `var_export()` of the options shows the key, so do not use it. |
| `enabled` | `MOTHTRAP_ENABLED`, else `true` | `false` turns off all sends, for example in tests. |
| `environment` | `MOTHTRAP_ENVIRONMENT`, else `production` | The environment of the events. |
| `release` | `MOTHTRAP_RELEASE`, else the commit of `.git/HEAD` | The release of the events. |
| `dist` | `null` | The build of the release. |
| `server_name` | the host name | The server name in the events. |
| `tags` | `[]` | Tags for all events, for example `['region' => 'mx']`. |
| `debug` | `MOTHTRAP_DEBUG`, else `false` | Logs the cause for each event that does not go out. |
| `min_level` | `null` | The lowest level that goes out: `debug`, `info`, `warning`, `error`, `critical` or `fatal`. |
| `ignore_exceptions` | `[]` | Class names. The subclasses count too. |
| `ignore_messages` | `[]` | Parts of the message. |
| `ignore_transactions` | `[]` | Transaction names, for example `GET /up`. |
| `ignore_loggers` | `[]` | Logger names. |
| `sample_rate` | `1.0` | The share of the events that go out, from 0 to 1. |
| `before_send` | `null` | `fn (array $event, ?Throwable $hint): ?array`. Changes the event, or returns `null` to drop it. If it throws, the SDK drops the event. |
| `before_breadcrumb` | `null` | `fn (array $breadcrumb): ?array`. Changes the breadcrumb, or returns `null` to drop it. |
| `max_breadcrumbs` | `50` | The breadcrumbs that an event keeps, from 0 to 100. |
| `send_user_email` | `false` | Sends the email of a user that an integration finds. It has no effect on `setUser()`. |
| `send_user_name` | `false` | Sends the names of a user that an integration finds. It has no effect on `setUser()`. |
| `send_user_ip` | `true` | Sends the IP address of the visitor, from `REMOTE_ADDR`, as `ip_address` of the user. |
| `send_exception_properties` | `false` | Sends the public properties of an exception. See [Privacy defaults](#privacy-defaults). |
| `request_body` | `never` | `never`, `small` (10 KiB or less) or `always` (64 KiB or less). The SDK never sends a file upload. |
| `request_headers` | `[]` | More request headers to send. |
| `include_frame_vars` | `false` | Sends the arguments of each call. They can have personal data. |
| `scrub` | `true` | Replaces secrets with `[Filtered]` before the send. With `false`, only the user still has the rules for credentials. |
| `scrub_fields` | `[]` | More key names to filter. |
| `scrub_allow` | `[]` | Exact key names that the scrubber keeps, for example `cookie_consent`. |
| `attach_stacktrace` | `false` | Adds the call stack to a message. |
| `context_lines` | `5` | The source lines before and after each frame line, from 0 to 5. |
| `in_app_include` | `[]` | Path prefixes of the frames that are in your app. |
| `in_app_exclude` | `[]` | Path prefixes of the frames that are not in your app. |
| `project_root` | the folder of `vendor/` | Frame paths are relative to this folder. |
| `register_error_handlers` | `true` | Installs the exception, error and shutdown handlers. |
| `error_types` | `E_ALL` | The PHP errors that the error handler reads. `0` installs no error handler. |
| `capture_error_types` | `0` | The PHP errors that become events. The others become breadcrumbs. |
| `mode` | `auto` | `request` sends at the end of the request. `worker` also sends while the process runs. `auto` is `worker` in the CLI. |
| `flush_after_response` | `true` | Closes the PHP session, and ends the response under PHP-FPM, before the last send. |
| `timeout` | `2.0` | The time limit of one flush, in seconds. The maximum is 2.0. |
| `connect_timeout` | `1.0` | The time limit of the connection, in seconds. The maximum is 1.0. |
| `outage_pause` | `60` | The length of the outage pause, in seconds, from 1 to 3600. |
| `max_buffer_items` | `500` | The events that the buffer keeps. A full buffer drops the new events. |
| `max_buffer_bytes` | `5242880` | The bytes of JSON that the buffer keeps. |
| `compress` | `true` | Compresses a body larger than 1 KiB with gzip. |
| `logger` | `error_log()` | `fn (string $message): void`. Gets the log lines of the SDK. Do not send these lines to Mothtrap. |
| `state_store` | a private folder in the temporary folder | A `StateStoreInterface` that shares the outage pause between processes. |
| `transport` | the HTTP transport | A `TransportInterface`. Use `MemoryTransport` to read the events in a test. |
| `http_client` | cURL, else PHP streams | An `HttpClientInterface` that sends the requests. |
| `collect_request` | `true` | Adds the data of the web request to the events. |
| `sdk` | this package | The SDK name and version. Only for packages that use this SDK. |
| `max_retries` | no effect | Remove it before version 1.0.0. |
| `max_retry_wait` | no effect | Remove it before version 1.0.0. |

### HTTPS and internal hosts

The URL must start with `https://`, because each request has the server key. The SDK accepts `http://` only for these hosts:

- `localhost`, and a name with no dot, for example the Docker Compose service `http://mothtrap:8080`.
- A name that ends in `.localhost`, `.test`, `.internal` or `.local`.
- A loopback or private address: `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `::1` and `fc00::/7`.

Link-local addresses (`169.254.0.0/16`, `fe80::/10`) need `https://`. The SDK does no DNS lookup. If a name with no dot goes to a public address in your network, use `https://`. The URL must have no user name and no password.

## Choose what to report

These rules apply to automatic and to manual captures:

```php
use App\Exceptions\ApiError;
use Mothtrap\Mothtrap;

Mothtrap::init([
    'min_level' => 'warning',
    'ignore_transactions' => ['GET /up', 'GET /health/*'],
    'ignore_messages' => ['Connection reset by peer', '/^Invalid user agent/i'],
    'before_send' => fn (array $event, ?\Throwable $hint): ?array => $hint instanceof ApiError && $hint->isTemporary() ? null : $event,
]);
```

- A text in `ignore_messages` matches a part of the message.
- A text in `ignore_transactions` and `ignore_loggers` matches the full name. `*` stands for any characters.
- A text between two `/` is a regular expression.
- Upper case and lower case are different.

If an event is missing, set `debug` to `true` and read the cause in the log.

## Privacy defaults

The SDK sends the user fields that [your app gives](#identify-the-user) and the IP address of the visitor. To keep the address out, set `send_user_ip` to `false`.

By default, the SDK does not send:

- The request body, the cookies and the environment variables.
- The arguments of the calls and the public properties of an exception.
- Request headers that are not in this list: `Accept`, `Accept-Language`, `Content-Type`, `Content-Length`, `Host`, `Origin`, `Referer`, `User-Agent` and `X-Request-Id`.

The scrubber replaces passwords, tokens, API keys, card numbers and email addresses with `[Filtered]`, in keys and in text. In the user of the event, an email address stays.

- The scrubber cannot find each secret. It does not find a short token in a URL path, or an argument with no name in a command line. It also keeps the value of a key such as `card` or `salt`. Remove these values in `before_send`, or add the key to `scrub_fields`.
- `scrub_allow` applies everywhere, also in the query and the body of a request. Never give it the name of a credential, for example `code`.
- An exception property can have a name, a phone number or a bank account, and the scrubber does not know these values. Set `send_exception_properties` to `true` only if your exceptions have no such data.

[Privacy](https://github.com/amedina068/mothtrap-php/blob/main/docs/privacy.md) has all the rules of the scrubber.

### Objects in the data

The SDK runs no code of your objects, so a capture starts no database query. A model gives its attributes. An object with `jsonSerialize()`, `toArray()` or `toJson()` can give only its class name. To send the data of a DTO, give the array:

```php
use Mothtrap\Mothtrap;

Mothtrap::setExtra('order', $dto->toArray());
```

CAUTION: If a class has its own `toArray()` but does not implement `JsonSerializable`, `Arrayable` or `Jsonable`, the event has all its public properties. Add one of these interfaces, or make the private data private.

[Event data](https://github.com/amedina068/mothtrap-php/blob/main/docs/event-data.md) has the result for each type of object, and the size limits.

## When Mothtrap is down

The SDK sends on the thread of the app, so it has short limits. It sends each batch one time, and one flush takes 2 seconds at most. After a failed or slow flush, it sends nothing for 60 seconds (`outage_pause`). The events of this pause are lost, and your app continues.

Under PHP-FPM, the user has the response before the send. In another web server, the user waits for the send. With PHP 8.2 or with no `ext-curl`, a DNS server that does not answer can cost more than 2 seconds.

[Sending](https://github.com/amedina068/mothtrap-php/blob/main/docs/sending.md) has the action for each answer of the server, the log lines and the DNS settings.

## Troubleshooting

The SDK writes its problems to the PHP error log with the prefix `[mothtrap]`. In a web server, it writes a setup problem one time in an hour. Under PHP-FPM, a line can come with the next request.

| Log line or code | Fix |
|---|---|
| `missing_key`, `malformed_key` | Set `MOTHTRAP_KEY` to the server key. It starts with `mts_`, or with `rbs_` if it is old. |
| `invalid_key` | The key is wrong or rotated. Rotate the key on the Keys page, then use the new key. |
| `key_disabled` | Enable the key on the Keys page, or use another key. |
| `key_in_query` | Remove the key from `MOTHTRAP_URL`. |
| `server_key_in_browser` | Find the proxy that adds an `Origin` header to the request. |
| `unknown_version`, or a `404` with no Mothtrap error code | Correct `MOTHTRAP_URL`, or update a server older than v0.4.0. |
| "The URL must start with https://" | Use `https://`, or an [internal host](#https-and-internal-hosts). |
| "The URL has user info" | Remove the user name and the password from the URL. |
| "The key has a space or a control character" | Copy the key again, with no line break. |
| "Outage pause of 60 seconds for ..." | Read the cause in the line. The SDK sends again after the pause. |
| "This process drops its events for ..." | Read the cause and the end of the wait in the line. |
| "Rate limit of ..." | Raise the limit of the key, or lower `sample_rate`. |
| "The buffer is full" | Call `Mothtrap::flush()` more often, or raise the limit. |
| A PHP warning makes no breadcrumb | See [Apps with their own error handler](#apps-with-their-own-error-handler). |

## Support

| SDK | PHP | Protocol | Oldest Mothtrap server |
|---|---|---|---|
| 0.4 to 0.10 | 8.2, 8.3, 8.4, 8.5 | 1.3 | v0.4.0. Deploys need v0.6.0. |
| 0.3 | 8.2, 8.3, 8.4, 8.5 | 1.2 | v0.4.0. Deploys need v0.6.0. |
| 0.2 | 8.2, 8.3, 8.4, 8.5 | 1.1 | v0.4.0 |
| 0.1 | 8.2, 8.3, 8.4, 8.5 | 1.0 | v0.4.0 |

The package needs `ext-json`. It uses `ext-curl` and `ext-zlib` if PHP has them.

## More

- [Deploys](https://github.com/amedina068/mothtrap-php/blob/main/docs/deploys.md)
- [Upgrade](https://github.com/amedina068/mothtrap-php/blob/main/docs/upgrade.md), also from `rustybar-php`
- [Changelog](https://github.com/amedina068/mothtrap-php/blob/main/CHANGELOG.md)
- [Development](https://github.com/amedina068/mothtrap-php/blob/main/docs/CONTRIBUTING.md) and [releases](https://github.com/amedina068/mothtrap-php/blob/main/docs/RELEASING.md)

## License

MIT. See [LICENSE](https://github.com/amedina068/mothtrap-php/blob/main/LICENSE).
