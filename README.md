# mothtrap-php

Mothtrap (formerly rustybar) is a self-hosted error tracker. This package is the PHP SDK of [Mothtrap](https://github.com/amedina068/mothtrap). It sends errors and log messages with the Mothtrap ingest protocol v1.

This package has no framework code. For a Laravel app, install [`mothtrap/mothtrap-laravel`](https://github.com/amedina068/mothtrap-laravel) instead. It uses this package.

## Support

| SDK | Protocol | Oldest mothtrap | PHP |
|---|---|---|---|
| Unreleased (`main`) | 1.2 | v0.4.0 for events, v0.6.0 for deploys | 8.2, 8.3, 8.4, 8.5 |
| 0.2.x | 1.1 | v0.4.0 | 8.2, 8.3, 8.4, 8.5 |
| 0.1.x | 1.0 | v0.4.0 | 8.2, 8.3, 8.4, 8.5 |

The package needs `ext-json`. It uses `ext-curl` when it is there, else the PHP HTTP streams. It uses `ext-zlib` for gzip.

## Install

```sh
composer require mothtrap/mothtrap-php
```

## Quick start

1. Open the project in Mothtrap. Copy the server key (`mts_...`) from the Keys page.
2. Set the URL and the key in the environment:

   ```dotenv
   MOTHTRAP_URL=https://errors.example.com
   MOTHTRAP_KEY=mts_...
   ```

3. Start the SDK as early as possible, for example in `public/index.php`:

   ```php
   require __DIR__.'/../vendor/autoload.php';

   Mothtrap\Mothtrap::init([
       'environment' => 'production',
   ]);
   ```

`init()` registers three handlers: one for uncaught exceptions, one for PHP errors and one for fatal errors at shutdown. Each handler keeps the handler that the app had before. The SDK sends the events after the script ends.

## Send events

```php
use Mothtrap\Level;
use Mothtrap\Mothtrap;
use Mothtrap\Scope;

try {
    $payments->charge($order);
} catch (Throwable $exception) {
    Mothtrap::captureException($exception);
}

Mothtrap::captureMessage('Order {order} failed', Level::Warning, ['order' => $order->id]);

Mothtrap::addBreadcrumb('Cart loaded', 'app');

Mothtrap::configureScope(function (Scope $scope): void {
    $scope->setUser(['id' => $user->id]);
    $scope->setTag('tenant', 'acme');
    $scope->setContext('order', ['id' => 7]);
});

Mothtrap::withScope(function (Scope $scope) use ($exception): void {
    $scope->setFingerprint(['payments', '{{ default }}']);
    Mothtrap::captureException($exception);
});
```

A message with a placeholder, such as `{order}`, keeps its template. Mothtrap groups the events of one template in one issue.

| Method | Effect |
|---|---|
| `Mothtrap::init(array $options): Client` | Makes the global client. |
| `Mothtrap::captureException(Throwable $e): ?string` | Sends an exception. Returns the event id. A second capture of the same exception object does nothing. |
| `Mothtrap::captureMessage(string $message, Level\|string $level = Level::Info, array $params = []): ?string` | Sends a message. |
| `Mothtrap::captureEvent(array $event): ?string` | Sends an event in the shape of the protocol. |
| `Mothtrap::addBreadcrumb(string $message, string $category, string $type, Level $level, array $data)` | Adds a breadcrumb. |
| `Mothtrap::configureScope(callable $callback)` | Changes the scope of the next events. |
| `Mothtrap::withScope(callable $callback)` | Changes a copy of the scope in the callback only. |
| `Mothtrap::setUser()`, `setTag()`, `setContext()`, `setExtra()` | Short forms of `configureScope`. |
| `Mothtrap::flush(): array` | Sends the buffered events now. Returns one `SendResult` for each request. |

Each method does nothing before `init()`. Each method catches its own errors. The SDK never throws into the app.

## Send a deploy

A deploy tells Mothtrap that a release went to an environment, and which commit it holds. Then Mothtrap knows the commit of each event of that release. A deploy needs Mothtrap server v0.6.0 or later (protocol 1.2).

Send one deploy from the deploy script, after the new release is live:

```php
use Mothtrap\Deploy;
use Mothtrap\GitInfo;
use Mothtrap\Mothtrap;

$client = Mothtrap::init(['register_error_handlers' => false]);

$result = $client->deploy(new Deploy(
    release: 'shop@2.4.0',
    environment: 'production',
    commit: GitInfo::detectCommit(__DIR__),
    repository: GitInfo::detectRepository(__DIR__),
    name: 'forge #123',
    url: 'https://forge.example.com/deployments/123',
));

echo $result->message, "\n";
exit($result->ok() ? 0 : 1);
```

`Client::deploy()` sends the deploy at once, in its own request, and waits for the answer. The buffered events stay in the buffer. The method never throws. `Mothtrap::deploy()` does the same with the global client.

| Field of `Deploy` | Rule |
|---|---|
| `release` | Necessary. 1 to 200 characters. Use the same value as the `release` option. |
| `environment` | Necessary. 1 to 64 characters. Use the same value as the `environment` option. |
| `commit` | 7 to 40 hex characters. Send the full 40 characters. The SDK changes uppercase to lowercase. |
| `repository` | `owner/name`, for example `acme/shop`. Not a URL. It needs a `commit`. |
| `name` | 1 to 200 characters, for example the deploy tool and its run number. |
| `url` | The page of the deploy in the deploy tool. It starts with `http://` or `https://`, 2,048 characters or less. |
| `startedAt`, `finishedAt` | A `DateTimeInterface`. The server uses `finishedAt`, else `startedAt`, else the time when it received the deploy. |

The constructor of `Deploy` throws an `InvalidArgumentException` when a value breaks a rule. Thus a bad SHA, such as `HEAD`, never leaves the app. An empty optional value is the same as no value.

`GitInfo` reads the git files and runs no shell command:

| Method | Returns |
|---|---|
| `GitInfo::detectCommit(?string $root)` | `MOTHTRAP_COMMIT`, else the full SHA of `.git/HEAD`. A branch ref comes from its file, else from `.git/packed-refs`. |
| `GitInfo::detectRepository(?string $root)` | `MOTHTRAP_REPOSITORY`, else the `origin` URL of `.git/config` as `owner/name`. Both `git@github.com:acme/shop.git` and `https://github.com/acme/shop.git` give `acme/shop`. |

With no `.git` folder and no variable, both methods return `null`. Then the deploy has no commit, and the server still accepts it.

`DeployResult` has these fields:

| Field | Value |
|---|---|
| `ok()` | `true` when the server accepted the deploy. |
| `message` | One line for people, for example "The server accepted the deploy." |
| `code` | `null` on success. Else the code of the refusal (below). |
| `id` | The item id of the deploy. |

| `code` | Cause |
|---|---|
| `browser_key` | The key starts with `mtp_` or `rbp_`. Only a server key can send a deploy. The SDK sends no request. |
| `missing_url_or_key`, `invalid_url` | The SDK has no URL or no key, or the URL is not valid. The SDK sends no request. |
| `sdk_disabled` | The option `enabled` is `false`. |
| `unsupported_item_type` | The server is older than v0.6.0. The message gives the protocol of the server. |
| `item_type_not_allowed` | The server refused the key for deploys. |
| `invalid_item` | The server refused a value. The message gives the server text. |
| `network_error` | The request did not reach the server. |
| `blocked`, `turned_off` | An earlier answer of the server blocks deploys or turned off the SDK. The SDK sends no request. |
| An answer code, for example `key_disabled` | The server refused the request. The message gives the fix. |

## Upgrade from rustybar-php 0.1

Version 0.2.0 renames the package. Protocol 1.1 changes only the names. The server key stays the same.

1. Replace the package:

   ```sh
   composer remove rustybar/rustybar-php
   composer require mothtrap/mothtrap-php
   ```

2. Change the namespace `Rustybar\` to `Mothtrap\`. The entry point `Rustybar\Rustybar` is now `Mothtrap\Mothtrap`.
3. Rename the environment variables: `RUSTYBAR_URL`, `RUSTYBAR_KEY`, `RUSTYBAR_ENVIRONMENT` and `RUSTYBAR_RELEASE` become `MOTHTRAP_URL`, `MOTHTRAP_KEY`, `MOTHTRAP_ENVIRONMENT` and `MOTHTRAP_RELEASE`.

Until version 1.0.0, the SDK reads an old `RUSTYBAR_*` name when the `MOTHTRAP_*` name is not set. It then logs one warning for each old name. A server key that starts with `rbs_` stays valid. A new or rotated key starts with `mts_`.

The SDK sends the header `Mothtrap-Protocol: 1.1`. It reads the rate limits from `Mothtrap-Rate-Limits`, else from `Rustybar-Rate-Limits`. Thus it works with rustybar v0.4.0 and with Mothtrap v0.5.0 and later.

## Options

| Option | Default | Effect |
|---|---|---|
| `url` | `MOTHTRAP_URL` | The base URL of the Mothtrap server. It must start with `https://`. The SDK accepts `http://` only for an internal host (see [HTTPS and internal hosts](#https-and-internal-hosts)). A URL with a user name or a password is not valid. If the URL is not valid, the SDK logs one error and sends nothing. |
| `key` | `MOTHTRAP_KEY` | The server key of the project (`mts_...`). A key from before the rename starts with `rbs_` and stays valid. `var_dump()`, `print_r()`, `dd()` and `json_encode()` of the options show `[Filtered]` in place of the key. `var_export()` shows the key, so do not use it on the options. |
| `enabled` | `true` | `false` turns off all sends. Use it in tests. |
| `environment` | `MOTHTRAP_ENVIRONMENT`, else `production` | The environment of the events. |
| `release` | `MOTHTRAP_RELEASE`, else the commit of `.git/HEAD` | The release of the events. The SDK reads the git files and runs no command. |
| `dist` | `null` | The build of the release. |
| `server_name` | the host name | The `server_name` of the events. |
| `sample_rate` | `1.0` | The share of the events that the SDK sends, from 0 to 1. |
| `before_send` | `null` | `fn (array $event, ?Throwable $hint): ?array`. Changes the event, or returns `null` to drop it. |
| `before_breadcrumb` | `null` | `fn (array $breadcrumb): ?array`. Changes the breadcrumb, or returns `null` to drop it. |
| `ignore_exceptions` | `[]` | Class names. The SDK drops an exception of these classes and their subclasses. |
| `max_breadcrumbs` | `50` | The number of breadcrumbs that the scope keeps (0 to 100). |
| `send_user_email` | `false` | Sends `user.email`. |
| `send_user_name` | `false` | Sends `user.username` and `user.name`. |
| `send_user_ip` | `false` | Sends `user.ip_address` (from `REMOTE_ADDR` in a web request). |
| `in_app_include`, `in_app_exclude` | `[]` | Path prefixes. A frame that matches gets `in_app`. With no rule, the server decides. |
| `project_root` | the folder of `vendor/` | Frame paths are relative to this folder. |
| `context_lines` | `5` | The source lines before and after each frame line (0 to 5). |
| `include_frame_vars` | `false` | Sends the arguments of each call. |
| `attach_stacktrace` | `false` | Adds the call stack to a message event. |
| `request_body` | `never` | `never`, `small` (10 KiB or less) or `always` (64 KiB or less). A file upload is never sent. |
| `request_headers` | `[]` | More header names to send. The default allow list is `Accept`, `Accept-Language`, `Content-Type`, `Content-Length`, `Host`, `Origin`, `Referer`, `User-Agent`, `X-Request-Id` and `X-Forwarded-For`. The SDK sends `X-Forwarded-For` only when `send_user_ip` is `true` or when this option has the name. |
| `scrub` | `true` | Removes secrets before the send. The rules are the default PII rules of the server, plus the rules of "Privacy defaults". |
| `scrub_fields` | `[]` | More key words to remove. |
| `timeout` | `2.0` | The total timeout of one request, in seconds. |
| `connect_timeout` | `1.0` | The connect timeout, in seconds. |
| `mode` | `auto` | `request` sends one time with no retry. `worker` sends in batches and retries. `auto` is `worker` in the CLI and `request` in a web server. |
| `max_retries` | `3` | The retries in the `worker` mode. |
| `max_retry_wait` | `10.0` | The longest `Retry-After` that a worker waits for. A longer wait drops the batch. |
| `compress` | `true` | Compresses a body larger than 1 KiB with gzip. |
| `register_error_handlers` | `true` | Registers the three PHP handlers. |
| `error_types` | `E_ALL` | The PHP errors that the error handler reads. |
| `capture_error_types` | `0` | The PHP errors that become events. The other errors become breadcrumbs. |
| `flush_after_response` | `true` | Under PHP-FPM, ends the response before the send. It has no effect in other servers, in the CLI and in queue workers. |
| `logger` | `error_log()` | `fn (string $message): void`. The SDK logs its own problems here, one time for each message. |
| `transport` | the HTTP transport | A `TransportInterface`. `MemoryTransport` keeps the events for the tests of an app. |
| `state_store` | in the process | A `StateStoreInterface` for the turn-off state and the rate limits. The key names in the store have a hash of the URL and the key, so two apps on one store do not share the state. |

## HTTPS and internal hosts

The SDK sends the server key in each request. On plain HTTP, each network hop between the app and the server can read the key. Thus the SDK needs `https://` for a public host.

An app in Docker often reaches Mothtrap by an internal name, for example the Compose service `mothtrap`, with no TLS. The SDK accepts `http://` for these internal hosts:

| Host | Example |
|---|---|
| `localhost` | `http://localhost:8000` |
| A name with no dot, for example a Docker Compose service name | `http://mothtrap:8000` |
| A name that ends in `.localhost`, `.test`, `.internal` or `.local` | `http://mothtrap.internal`, `http://host.docker.internal` |
| A loopback or private IPv4 address: `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16` | `http://172.18.0.5:8000` |
| The IPv6 loopback `::1`, or a unique local IPv6 address (`fc00::/7`) | `http://[fd00::5]:8000` |

The SDK refuses `http://` for all other hosts:

- Public names and public IP addresses.
- Link-local addresses (`169.254.0.0/16` and `fe80::/10`). Cloud metadata services use these addresses.
- An IPv4 address in a form other than four decimal numbers, for example `0x7f000001`, `2130706433` or `127.1`.
- A name with no dot plus a trailing dot, for example `mothtrap.`. The trailing dot makes it a public top-level domain.

The SDK reads the host from the URL text only. It does no DNS lookup. If a name with no dot resolves to a public address in your network, use `https://`.

## Privacy defaults

The SDK sends little personal data by default:

- `user` has only `id`. The email, the name and the IP address need an option.
- `request.headers` has only the allow list. `Authorization`, `Cookie`, `Set-Cookie` and `Proxy-Authorization` are never sent unless you add them by name.
- No request body, no cookies, no environment variables and no frame arguments.
- The scrubber puts `[Filtered]` in place of the value of each sensitive key (`password`, `token`, `secret`, `session`, `cookie` and more) and of each card number.

The scrubber has these rules in addition to the default PII rules of the server:

- More key words. A key that contains `signature`, `jwt`, `bearer`, `sessid` or `dsn` is sensitive. `sig`, `otp`, `pin` and `sid` must be a whole part of the key, for example `otp_code`. `code` and `key` must be the whole key or its last part, for example `user[code]`. So `status_code` and `cache_key` stay.
- Value patterns for free text. These values become `[Filtered]`: an email address, a `Bearer` token, a JSON Web Token, a Mothtrap key (`mts_`, `mtp_`, `rbs_` or `rbp_`), a bcrypt or Argon2 hash, the password in `scheme://user:password@host`, and the value of `key=value` or `"key": "value"` with a sensitive key.
- The free text is the exception messages, `message.formatted`, `message.params`, the breadcrumb messages, the tag values, the transaction, a request body that is a string, the query values and the source lines of the frames.
- A placeholder with a sensitive name, for example `{password}`, gets `[Filtered]` in place of its value.
- A nested query parameter keeps its key name in the PHP form, for example `user[password]`.
- The `Referer` and `Origin` headers, the request URL and the URL of a breadcrumb get the URL rules. A part of the URL path becomes `[Filtered]` when it looks like a token: 32 or more letters, digits, `-` and `_`, with a digit, and not a UUID. A shorter token in the path stays. If your routes have short tokens in the path, remove them in `before_send`.
- A JSON request body that does not parse gets the key rules on its keys, as on the server.

## What the SDK sends

- A frame has the function that holds its line. The throw frame has the function that threw. The oldest frame (the main script) has no function.
- PHP 8.4 puts the file of a closure into its name. The SDK makes that path relative to the project root, so a new deploy folder does not change the name.
- The serializer stops at depth 5, at 1,024 characters for each string and at 100 keys for each array. An event is at most 1 MiB.
- The serializer reads an Eloquent model through its attributes, with no hidden attribute. It does not call `toArray()`, so no accessor or relation runs a query.
- A `Countable` object with more than 100 items gives its first 100 items. The serializer does not call its `jsonSerialize()`.
- For a fatal error at shutdown, the serializer calls no method of the objects of the app. It reads only their public properties.
- A breadcrumb keeps a serialized copy of its data, not the live objects.
- A capture inside `before_send`, an event processor or a log handler of the SDK is dropped. So the capture does not recurse.

## Sending and retries

| Answer | What the SDK does |
|---|---|
| `202`, `422` | Done. The SDK never sends a rejected item again. |
| A network error, `408`, `500`, `502`, `503`, `504` | A worker retries 3 times with a random wait of up to 1, 2 and 4 seconds. A web request does not retry. |
| `429` | Waits for `Retry-After` when it is 10 seconds or less (worker only). Until then, the SDK drops new events of the blocked types. A block is at most 300 seconds. |
| `413` | Splits the batch in two halves one time. |
| `400`, `415` | Drops the batch and logs one error. |
| `401`, `403`, `404`, `405` | Turns off the client for 10 minutes and logs one error. |

The requests and the waits of one batch take at most 15 seconds. After that, the worker drops the batch. The SDK keeps at most 64 KiB of the body of an answer. The stream client stops the read at `timeout`.

## Troubleshooting

The SDK logs one line for each problem, with the prefix `[mothtrap]`.

| Error code | Cause | Fix |
|---|---|---|
| `missing_key`, `malformed_key` | No key, or not the key form. | Set `MOTHTRAP_KEY` to the server key. It starts with `mts_`, or with `rbs_` for a key from before the rename. |
| `invalid_key` | The key is unknown or rotated. | Copy the current server key from the Keys page. |
| `key_disabled` | The key is off. | Turn the key on, or use another key. |
| `key_in_query` | A server key in the URL. | Do not put the key in `MOTHTRAP_URL`. |
| `server_key_in_browser` | The request had an `Origin` header. | A PHP app does not send `Origin`. Look for a proxy that adds it. |
| `unknown_version`, or a plain `404` | The server is older than v0.4.0, or the URL is wrong. | Upgrade Mothtrap, or correct `MOTHTRAP_URL`. |
| `rate_limited` | The key is over its limit. | Raise the limit of the key, or lower `sample_rate`. |
| "The URL must start with https://" | `MOTHTRAP_URL` uses `http://` for a host that is not internal. | Use `https://`, or an internal host name (see [HTTPS and internal hosts](#https-and-internal-hosts)). |
| "The URL has user info" | `MOTHTRAP_URL` has a user name or a password. | Remove them from the URL. |

## Development

You need PHP 8.2 or later with Composer, Node 22.12 or later, and git.

```sh
git clone https://github.com/amedina068/mothtrap-php.git
cd mothtrap-php
composer install
scripts/fetch-protocol.sh
```

`scripts/fetch-protocol.sh` clones the [mothtrap-protocol](https://github.com/amedina068/mothtrap-protocol) tag of `.protocol-ref` into `.mothtrap-protocol/`. The tests validate each batch against its JSON Schema and send batches to its reference server.

| Check | Command |
|---|---|
| Tests | `vendor/bin/phpunit` |
| Format | `vendor/bin/pint --test` |
| Static analysis (level max) | `vendor/bin/phpstan analyse` |
| Version and CHANGELOG | `php scripts/check-version.php` |
| Contract suite | `node .mothtrap-protocol/contract/runner/run.mjs --root .` |

The contract suite runs the `php-plain` driver of `contract/drivers/` against the scenarios of the pinned protocol tag. To test against a local checkout of mothtrap-protocol, set `MOTHTRAP_PROTOCOL_DIR` to its folder for the tests, and run its runner with `--root .`.

The pinned tag has protocol 1.1, so it has no deploy item. Until `.protocol-ref` names a tag of protocol 1.2, the deploy tests validate the batches against `tests/Fixtures/deploy-1.2.schema.json`. That file is a copy of the deploy rules of protocol 1.2. The reference server test of a deploy runs only with a checkout of protocol 1.2 in `MOTHTRAP_PROTOCOL_DIR`.

[`docs/RELEASING.md`](docs/RELEASING.md) describes the release to Packagist.

## License

MIT. See [LICENSE](LICENSE).
