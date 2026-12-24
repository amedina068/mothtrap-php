# mothtrap-php

Mothtrap (formerly rustybar) is a self-hosted error tracker. This package is the PHP SDK of [Mothtrap](https://mothtrap.amedina.me). It is on [Packagist](https://packagist.org/packages/mothtrap/mothtrap-php). It sends errors and log messages with the Mothtrap ingest protocol v1.

This package has no framework code. For a Laravel app, install [`mothtrap/mothtrap-laravel`](https://github.com/amedina068/mothtrap-laravel) instead. It uses this package.

## Support

| SDK | Protocol | Oldest mothtrap | PHP |
|---|---|---|---|
| 0.7.x | 1.3 | v0.4.0 for events, v0.6.0 for deploys | 8.2, 8.3, 8.4, 8.5 |
| 0.6.x | 1.3 | v0.4.0 for events, v0.6.0 for deploys | 8.2, 8.3, 8.4, 8.5 |
| 0.5.x | 1.3 | v0.4.0 for events, v0.6.0 for deploys | 8.2, 8.3, 8.4, 8.5 |
| 0.4.x | 1.3 | v0.4.0 for events, v0.6.0 for deploys | 8.2, 8.3, 8.4, 8.5 |
| 0.3.x | 1.2 | v0.4.0 for events, v0.6.0 for deploys | 8.2, 8.3, 8.4, 8.5 |
| 0.2.x | 1.1 | v0.4.0 | 8.2, 8.3, 8.4, 8.5 |
| 0.1.x | 1.0 | v0.4.0 | 8.2, 8.3, 8.4, 8.5 |

The package needs `ext-json`. It uses `ext-curl` when it is there, else a PHP stream socket. It uses `ext-zlib` for gzip.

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

`init()` registers three handlers: one for uncaught exceptions, one for PHP errors and one for fatal errors at shutdown. The exception handler of the app from before `init()` still runs. The SDK sends the events after the script ends.

If the app installed its own error handler before `init()`, the SDK does not install one. PHP does not tell which error types that handler wants, so the SDK cannot call it correctly. Then a PHP warning makes no breadcrumb, and `capture_error_types` has no effect. Exceptions and fatal errors still make events. To use both handlers, set `error_types` to the types of your handler:

```php
set_error_handler($handler, E_WARNING | E_USER_ERROR);

Mothtrap\Mothtrap::init(['error_types' => E_WARNING | E_USER_ERROR]);
```

CAUTION: Do not set `error_types` to more types than your handler has. The SDK calls your handler for each type in `error_types`. If your handler throws an exception for a notice, the request stops.

## Send events

```php
use Mothtrap\Level;
use Mothtrap\Mothtrap;
use Mothtrap\Scope;

try {
    $payments->charge($order);
} catch (\Throwable $exception) {
    Mothtrap::captureException($exception);

    // The changes of this scope apply only to the events in the callback.
    Mothtrap::withScope(function (Scope $scope) use ($order): void {
        $scope->setFingerprint(['payments', '{{ default }}']);
        Mothtrap::captureMessage('The payment of order {order} failed', Level::Error, ['order' => $order->id]);
    });
}

Mothtrap::captureMessage('Order {order} failed', Level::Warning, ['order' => $order->id]);

Mothtrap::addBreadcrumb('Cart loaded', 'app');

Mothtrap::configureScope(function (Scope $scope) use ($user): void {
    $scope->setUser(['id' => $user->id]);
    $scope->setTag('tenant', 'acme');
    $scope->setContext('order', ['id' => 7]);
});
```

A message with a placeholder, such as `{order}`, keeps its template. Mothtrap groups the events of one template in one issue.

| Method | Effect |
|---|---|
| `Mothtrap::init(array $options): Client` | Makes the global client. |
| `Mothtrap::captureException(Throwable $e): ?string` | Sends an exception. Returns the event id. A second capture of the same exception object does nothing. |
| `Mothtrap::captureMessage(string $message, Level\|string $level = Level::Info, array $params = []): ?string` | Sends a message. |
| `Mothtrap::captureEvent(array $event): ?string` | Sends an event in the shape of the protocol. The event must have a `message` or `exceptions`. |
| `Mothtrap::addBreadcrumb(string $message, string $category, string $type, Level $level, array $data)` | Adds a breadcrumb. |
| `Mothtrap::configureScope(callable $callback)` | Changes the scope of the next events. |
| `Mothtrap::withScope(callable $callback)` | Changes a copy of the scope in the callback only. |
| `Mothtrap::setUser()`, `setTag()`, `setContext()`, `setExtra()` | Short forms of `configureScope`. |
| `Mothtrap::flush(): array` | Sends the buffered events now. Returns one `SendResult` for each request. |

Each method does nothing before `init()`. Each method catches its own errors. The SDK never throws into the app.

## Choose what to report

These options apply to automatic and to manual captures. The SDK reads them in the order of the table, and an ignored event costs almost no time.

| Option | Default | Effect |
|---|---|---|
| `enabled` | `MOTHTRAP_ENABLED`, else `true` | `false` turns off all sends. Use it in tests. |
| `min_level` | none | The lowest level that goes out: `debug`, `info`, `warning`, `error`, `critical` or `fatal`. It only removes events. If a log integration has its own level, that level applies first, and `debug` writes no line for a record below it. |
| `ignore_exceptions` | `[]` | Class names. The SDK ignores an exception of these classes and their subclasses. |
| `ignore_loggers` | `[]` | Names of loggers, from the field `logger` of the event. |
| `ignore_transactions` | `[]` | Names of transactions, for example `GET /up`. |
| `ignore_messages` | `[]` | Parts of the message. For an exception, this is its own message, not the message of a previous exception. |
| `sample_rate` | `1.0` | The share of the events that the SDK sends, from 0 to 1. |
| `before_send` | `null` | `fn (array $event, ?Throwable $hint): ?array`. Changes the event, or returns `null` to drop it. If it throws, the SDK drops the event, because the event can still have private data. |
| `debug` | `MOTHTRAP_DEBUG`, else `false` | Writes one log line for each event that does not go out, with the cause. The line has no data of the event. |

A pattern is a text. Upper case and lower case are different.

- In `ignore_messages`, the message must contain the text.
- In `ignore_loggers` and `ignore_transactions`, the name must be equal to the text. `*` stands for any characters.
- A text between two `/` is a regular expression, for example `/^timeout/i`. After the last `/`, only the modifiers of PHP are valid.

If the SDK cannot read a pattern, it logs one line and ignores only that pattern.

Ignore the noise of a health check and of a bot:

```php
use Mothtrap\Mothtrap;

Mothtrap::init([
    'ignore_transactions' => ['GET /up', 'GET /health/*'],
    'ignore_messages' => ['Connection reset by peer', '/^Invalid user agent/i'],
]);
```

Send only errors, and find out why an event is missing:

```php
use Mothtrap\Mothtrap;

Mothtrap::init(['min_level' => 'error', 'debug' => true]);
```

Decide with your own code:

```php
use App\Exceptions\ApiError;
use Mothtrap\Mothtrap;

Mothtrap::init([
    'before_send' => fn (array $event, ?\Throwable $hint): ?array => $hint instanceof ApiError && $hint->isTemporary() ? null : $event,
]);
```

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
| `malformed_key` | The key has a space or a control character inside, so the SDK sends no request. Or the server refused the form of the key. |
| `sdk_disabled` | The option `enabled` is `false`. |
| `unsupported_item_type` | The server is older than v0.6.0. The message gives the protocol of the server. |
| `item_type_not_allowed` | The server refused the key for deploys. |
| `invalid_item` | The server refused a value. The message gives the server text. |
| `network_error` | The request did not reach the server. |
| `blocked`, `turned_off` | An earlier answer of the server blocks deploys or turned off the SDK. The SDK sends no request. |
| An answer code, for example `key_disabled` | The server refused the request. The message gives the fix. |

## Upgrade from 0.6

1. Look for a call of `set_error_handler()` that runs before `init()`. If your app has one, the SDK installs no error handler now, and `capture_error_types` has no effect. The SDK writes no log line about this.
2. If you want breadcrumbs or events for the PHP warnings of such an app, set `error_types` to the types of your handler. The [Quick start](#quick-start) has an example.
3. Expect some new issues one time. PHP warnings that a handler turns into an exception, fatal errors with PHP 8.5 and exceptions of an anonymous class make a new issue. The old issue gets no more events, so resolve it.
4. If your code uses the result of `captureEvent()`, accept `null` for an event with no message and no exceptions.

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

The SDK sends the header `Mothtrap-Protocol: 1.3`. It reads the rate limits from `Mothtrap-Rate-Limits`, else from `Rustybar-Rate-Limits`. Thus it works with rustybar v0.4.0 and with Mothtrap v0.5.0 and later.

## Options

The section [Choose what to report](#choose-what-to-report) has the other options.

| Option | Default | Effect |
|---|---|---|
| `url` | `MOTHTRAP_URL` | The base URL of the Mothtrap server. It must start with `https://`. The SDK accepts `http://` only for an internal host (see [HTTPS and internal hosts](#https-and-internal-hosts)). A URL with a user name or a password is not valid. If the URL is not valid, the SDK logs one error and sends nothing. |
| `key` | `MOTHTRAP_KEY` | The server key of the project (`mts_...`). A key from before the rename starts with `rbs_` and stays valid. `var_dump()`, `print_r()`, `dd()` and `json_encode()` of the options show `[Filtered]` in place of the key. `var_export()` shows the key, so do not use it on the options. If the key has a space or a control character inside, the SDK logs one error and sends nothing. |
| `environment` | `MOTHTRAP_ENVIRONMENT`, else `production` | The environment of the events. |
| `release` | `MOTHTRAP_RELEASE`, else the commit of `.git/HEAD` | The release of the events. The SDK reads the git files and runs no command. |
| `dist` | `null` | The build of the release. |
| `server_name` | the host name | The `server_name` of the events. |
| `before_breadcrumb` | `null` | `fn (array $breadcrumb): ?array`. Changes the breadcrumb, or returns `null` to drop it. |
| `tags` | `[]` | Tags for all events, for example `['region' => 'mx']`. `Client::reset()` keeps them. A tag of the scope or of the event with the same name wins. |
| `max_breadcrumbs` | `50` | The number of breadcrumbs that the scope keeps (0 to 100). All the breadcrumbs together have 256 KiB of JSON at most. The oldest ones go away first. |
| `send_user_email` | `false` | Sends `user.email`. |
| `send_user_name` | `false` | Sends `user.username`, `user.name` and the other names of the person. |
| `send_user_ip` | `false` | Sends `user.ip_address` (from `REMOTE_ADDR` in a web request). |
| `send_exception_properties` | `false` | Sends the public properties of an exception (see [Privacy defaults](#privacy-defaults)). |
| `in_app_include`, `in_app_exclude` | `[]` | Path prefixes. A frame that matches gets `in_app`. With no rule, the server decides. |
| `project_root` | the folder of `vendor/` | Frame paths are relative to this folder. |
| `context_lines` | `5` | The source lines before and after each frame line (0 to 5). |
| `include_frame_vars` | `false` | Sends the arguments of each call. |
| `attach_stacktrace` | `false` | Adds the call stack to a message event. |
| `request_body` | `never` | `never`, `small` (10 KiB or less) or `always` (64 KiB or less). A file upload is never sent. |
| `request_headers` | `[]` | More header names to send. The default allow list is `Accept`, `Accept-Language`, `Content-Type`, `Content-Length`, `Host`, `Origin`, `Referer`, `User-Agent`, `X-Request-Id` and `X-Forwarded-For`. The SDK sends `X-Forwarded-For` only when `send_user_ip` is `true` or when this option has the name. |
| `scrub` | `true` | Removes secrets before the send. The rules are the default PII rules of the server, plus the rules of "Privacy defaults". |
| `scrub_fields` | `[]` | More key words to remove. |
| `scrub_allow` | `[]` | Key names that the scrubber keeps, for example `cookie_consent` (see [Privacy defaults](#privacy-defaults)). |
| `timeout` | `2.0` | The time limit of one flush, with all its batches, in seconds. The maximum is 2.0. |
| `connect_timeout` | `1.0` | The connect timeout, in seconds. The maximum is 1.0. |
| `mode` | `auto` | `request` sends at the end of the request. `worker` also sends while the process runs (see [Queue workers](#queue-workers-and-other-long-running-processes)). `auto` is `worker` in the CLI and `request` in a web server. |
| `outage_pause` | `60` | The length of the outage pause, in seconds (1 to 3600). See [When Mothtrap is down](#when-mothtrap-is-down). |
| `max_buffer_items` | `500` | The number of events that the buffer keeps. When the buffer is full, the SDK drops the new events. |
| `max_buffer_bytes` | `5242880` | The bytes of JSON that the buffer keeps. An exception with 30 frames has about 28 KB, so about 160 of them fill the buffer. |
| `max_retries`, `max_retry_wait` | none | These options have no effect since version 0.5.0, because the SDK never retries. Remove them before version 1.0.0. |
| `compress` | `true` | Compresses a body larger than 1 KiB with gzip. |
| `register_error_handlers` | `true` | Registers the three PHP handlers. |
| `error_types` | `E_ALL` | The PHP errors that the error handler reads. `0` installs no error handler. If the app has an older error handler, see [Quick start](#quick-start). |
| `capture_error_types` | `0` | The PHP errors that become events. The other errors become breadcrumbs. If the app has an older error handler, this option needs `error_types` too. |
| `flush_after_response` | `true` | Closes the PHP session before the send at the end of the process. Under PHP-FPM, it also ends the response before the send. See [A web request](#a-web-request). |
| `logger` | `error_log()` | `fn (string $message): void`. The SDK logs its own problems here (see [The log lines](#the-log-lines)). Under PHP-FPM, use a logger that writes to a file. A logger that calls `error_log()` or writes to `php://stderr` can lose its lines after the response. Do not use a logger that sends its lines to Mothtrap. |
| `transport` | the HTTP transport | A `TransportInterface`. `MemoryTransport` keeps the events for the tests of an app. |
| `state_store` | a folder in the temporary folder | A `StateStoreInterface` for the outage pause, the turn-off state and the rate limits (see [The state store](#the-state-store)). With the option `transport`, the default is the memory of the process. The key names in the store have a hash of the URL and the key, so two apps on one store do not share the state. |

## HTTPS and internal hosts

The SDK sends the server key in each request. On plain HTTP, each network hop between the app and the server can read the key. Thus the SDK needs `https://` for a public host.

An app in Docker often reaches Mothtrap by an internal name, for example the Compose service `mothtrap`, with no TLS. The SDK accepts `http://` for these internal hosts:

| Host | Example |
|---|---|
| `localhost` | `http://localhost:8080` |
| A name with no dot, for example a Docker Compose service name | `http://mothtrap:8080` |
| A name that ends in `.localhost`, `.test`, `.internal` or `.local` | `http://mothtrap.internal`, `http://host.docker.internal` |
| A loopback or private IPv4 address: `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16` | `http://172.18.0.5:8080` |
| The IPv6 loopback `::1`, or a unique local IPv6 address (`fc00::/7`) | `http://[fd00::5]:8080` |

The SDK refuses `http://` for all other hosts:

- Public names and public IP addresses.
- Link-local addresses (`169.254.0.0/16` and `fe80::/10`). Cloud metadata services use these addresses.
- An IPv4 address in a form other than four decimal numbers, for example `0x7f000001`, `2130706433` or `127.1`.
- A name with no dot plus a trailing dot, for example `mothtrap.`. The trailing dot makes it a public top-level domain.

The SDK reads the host from the URL text only. It does no DNS lookup. If a name with no dot resolves to a public address in your network, use `https://`.

## Privacy defaults

The SDK sends little personal data by default:

- `user` has `id` and the fields that your app adds, for example `plan`. The SDK moves a field that Mothtrap does not know to `user.data`, with the rules of the table below.
- The context `exception` has the code of an exception, when it is not 0, and the SQLSTATE of a database error.
- `request.headers` has only the allow list. `Authorization`, `Cookie`, `Set-Cookie` and `Proxy-Authorization` are never sent unless you add them by name.
- No public property of an exception. A property can hold a name, a phone number or a bank account, and the scrubber does not know these values. If your exceptions have no such data, set `send_exception_properties` to `true`. Then the text, the numbers and the booleans of the public properties are in the context `exception`, for example `$orderId`. A name with the word `config`, `request`, `req`, `response`, `resp`, `headers`, `body`, `content`, `doc`, `history`, `args` or `kwargs` never goes out, for example `responseBody`.
- No request body, no cookies, no environment variables and no frame arguments.
- The scrubber puts `[Filtered]` in place of the value of each sensitive key (`password`, `token`, `secret`, `session`, `cookie` and more) and of each card number.

| Field of the user | Rule |
|---|---|
| `email`, `work_email`, `correo` and similar names | They need `send_user_email`. |
| `name`, `username`, `first_name`, `last_name`, `full_name`, `nickname`, `apellidos` and similar names | They need `send_user_name`, at each level. A nested `name` stays under `team`, `plan`, `company`, `organization`, `organisation`, `tenant`, `role`, `group`, `project`, `store`, `shop` and their plural forms. |
| A name with the word `ip`, `ips`, `ipv4`, `ipv6`, `ip_address` or `remote_addr`, for example `last_login_ip` | It needs `send_user_ip`. |
| `phone`, `mobile`, `address`, `street`, `birthday`, `birth_date`, `dob`, `telefono` and similar names | The value becomes `[Filtered]`, unless `scrub_allow` has the name. |

The key rules of the scrubber also apply to the fields that the SDK moves, also with `scrub` set to `false`. With `debug`, the SDK writes one line for each such field, with the option that keeps it. If your app gives its own `data` in the user, only `email`, `name`, `username` and the IP address need their options there.

The scrubber has these rules in addition to the default PII rules of the server:

- More key words. A key that contains `signature`, `jwt`, `bearer`, `sessid`, `dsn`, `passphrase`, `credential`, `encryption_key`, `license_key`, `recovery_code`, `access_code`, `security_code`, `verification_code`, `passcode`, `otpcode` or `contrase` is sensitive. The words with `_` also match with no separator, for example `accesskey`. `sig`, `otp`, `pin`, `sid`, `cvc`, `pass_code`, `pass_word`, `pass_phrase` and `cc_number` must be whole parts of the key, for example `otp_code` and `pin2`. `pass` and `dbpass` must be the last part, for example `db_pass`. `code`, `key` and `clave` must be the whole key or the part after `.` or `[`, for example `user[code]`. So `status_code`, `cache_key` and `pass_rate` stay.
- A key in camel case has the same rules, for example `dbPass`, `DBPass` and `accessKey`.
- These usual names stay: `author` and its forms, for example `author_id`, but not `authorize` or `authorizacion`. A number of tokens or of sessions, for example `token_count` and `session_minutes`. `boarding_pass`.
- `code` stays when the key before it ends with `country`, `countries`, `currency`, `currencies`, `postal`, `zip`, `error`, `errors`, `status` or `exception`, for example `country[code]`. `key` stays after `sort` and `cache`. This applies to an array and to its JSON text.
- `scrub_allow` keeps more names. It is the exact name of a key, but upper case, `-` and `_` do not count. The name applies everywhere, also in the query and the body of a request. So never give the name of a credential, for example `code`, because it can be a login code. The rules for the values still apply, for example the rule for card numbers. If a name is also in `scrub_fields`, the scrubber filters it. The Mothtrap server has its own key rules, and it can filter the value again.
- Value patterns for free text. These values become `[Filtered]`: an email address, a `Bearer` token, a JSON Web Token, a Mothtrap key (`mts_`, `mtp_`, `rbs_` or `rbp_`), a bcrypt or Argon2 hash, the password in `scheme://user:password@host`, and the value of `key=value` or `"key": "value"` with a sensitive key.
- Keys and tokens with a fixed form become `[Filtered]` in free text: AWS access key ids, Stripe keys and webhook secrets, GitHub tokens, Slack tokens, OpenAI and Anthropic keys, Google API keys, the `base64:` key of Laravel, and a private key in PEM form.
- `Basic` and base64 text becomes `Basic [Filtered]` when the text decodes to `user:password`. An email address with `%40` becomes `[Filtered]`.
- The value of a name such as `password`, `secret`, `token` or `api_key`, or of a name in `scrub_fields`, becomes `[Filtered]` in `'password' => 'x'` and `<password>x</password>`. In `password: x`, the value must have 6 or more characters with a letter and a digit. For a token, it must have 16 or more. So `Invalid password: too short` stays. The rules of a form also stay, for example `'password' => 'required|min:8'`.
- `card` and `salt` are normal words, so a key with this name keeps its value. The rule for card numbers applies to the value. If your app has secrets in these keys, add them to `scrub_fields`.
- Command options. The value of an option with a sensitive name becomes `[Filtered]`, for example `--password=x`, `--token x` and `'--api-key' 'x'`. The SDK does not find a secret in an argument with no name, or in a short option such as `-px`.
- The free text is the exception messages, `message.formatted`, `message.template`, `message.params`, the fingerprint, the breadcrumb messages, the tag values, the transaction, the request body, the query values, the headers, the cookies, `extra`, the contexts, `user.data`, the data of a breadcrumb and the source lines of the frames.
- The SDK scrubs a long text before the cut. If the cut is near a secret, the text can be shorter than its limit.
- PCRE can stop at one of its limits, for example `pcre.backtrack_limit`. Then the whole text becomes `[Filtered: the SDK could not scrub this text]`.
- A placeholder with a sensitive name, for example `{password}`, gets `[Filtered]` in place of its value.
- A nested query parameter keeps its key name in the PHP form, for example `user[password]`.
- The `Referer` and `Origin` headers, the request URL and the URL of a breadcrumb get the URL rules. A part of the URL path becomes `[Filtered]` when it looks like a token: 32 or more letters, digits, `-` and `_`, with a digit, and not a UUID. A shorter token in the path stays. If your routes have short tokens in the path, remove them in `before_send`.
- A JSON request body that does not parse gets the key rules on its keys, as on the server.
- A string in the data that starts as JSON text also gets the key rules on its keys, for example a JSON column of a model. The rules apply to JSON text that is cut, and to JSON text in a JSON string.

## What the SDK sends

- A frame has the function that holds its line. The throw frame has the function that threw. The oldest frame (the main script) has no function.
- An app or a framework can turn a PHP warning into an `ErrorException`. Then the first frame is the place of the warning, and the frames of the error handler are not in the event.
- A fatal error has one frame. With PHP 8.5 and later, it has the full stack, but not when the memory limit is the cause.
- With `send_exception_properties`, the SDK reads the stored values of the public properties. It calls no method, no getter and no property hook. The scrubber applies to the values. An exception class with its own `__debugInfo()` gives no properties.
- PHP 8.4 puts the file of a closure into its name. The SDK makes that path relative to the project root, so a new deploy folder does not change the name.
- The serializer stops at depth 5, at 1,024 characters for each string and at 100 keys for each array. An event is at most 1 MiB. When it is larger, the SDK first removes the user fields that it moved and the data that an integration added, and then other data. Each of these groups has 128 KiB at most.
- The serializer reads the data that an object already has in memory. It runs no code of the object, reads no iterator and starts no lazy object. So a log line or an event runs no query, and a generator or a cursor does not move. The next section shows the result for each type.
- A breadcrumb keeps a serialized copy of its data, not the live objects.
- A capture inside `before_send`, an event processor or a log handler of the SDK is dropped. So the capture does not recurse.

### Objects in the data

| Object | What the event has |
|---|---|
| An Eloquent model | Its attributes, as the database has them, with the rules of `$hidden` and `$visible`. No relation. A value with an accessor or a cast class becomes a marker. |
| A Laravel collection or paginator | Its first 100 items |
| A model, a collection or a paginator that hides data with its own code. The list is under this table. | The class name |
| An object of a class with its own `__debugInfo()` | The class name |
| A `LazyCollection`, a generator or a cursor | The class name |
| A UUID or ULID object of `ramsey/uuid` or `symfony/uid`, and a Laravel `Stringable` | Its text. A subclass in your app gives the class name. |
| Any other object with the interface `JsonSerializable`, or with `Arrayable` or `Jsonable` of Laravel, for example a DTO, a `JsonResource` or a `Fluent` | The class name, also when the object has public properties |
| A date | The date in RFC 3339 |
| An enum | Its value, or its name when it has no value |
| An exception | Its class and its message |
| Any other object | Its first 100 public properties, with no property that has a `get` hook |

If your class, its parent in your app or a trait has its own version of one of these methods, the event has only the class name:

- Model: `getHidden()`, `getVisible()`, `getAttributes()`, `getArrayableAttributes()`, `getArrayableItems()`, `attributesToArray()`, `toArray()`, `toJson()`, `jsonSerialize()`, `getCasts()`, `getMutatedAttributes()`, `castAttribute()`, `mutateAttribute()`, `mutateAttributeForArray()`, `addDateAttributesToArray()`, `addCastAttributesToArray()` or `addMutatedAttributesToArray()`.
- Collection or paginator: `all()`, `toArray()`, `toJson()` or `jsonSerialize()`.

The SDK does not run these methods, so it cannot know which data they remove. This rule also applies to the classes of other packages, for example a trait that changes `attributesToArray()`.

The SDK also does not run an accessor or a cast. If the app can change or hide a value of a model, the event has a marker and not the value of the database:

| Marker | The attribute has |
|---|---|
| `[Accessor]` | A method `getNameAttribute()`, or a method with the return type `Attribute`. The SDK cannot know if this method has only a `set` function. |
| `[Cast]` | A cast class of the app or of a package. An enum gives its value. If the app did not load the enum yet, the event has `[Cast]`, because the SDK loads no file of the app. |
| `[Encrypted]` | An `encrypted` cast, `AsEncryptedCollection` or `AsEncryptedArrayObject` |

Any other cast, for example `array` or `datetime`, gives the value of the database. If the event needs the value of an accessor, put it in the data, for example `['total' => $order->total]`.

CAUTION: If a class has its own `toArray()` but none of these interfaces, the event has all its public properties. If `toArray()` hides a property, add one of the interfaces to the class, or make the property private.

The SDK does not call `jsonSerialize()`, `toArray()` or `toJson()`, because these methods can run a query. If the event needs the data of a DTO, give the array to the SDK and not the object:

```php
use Mothtrap\Mothtrap;

Mothtrap::setExtra('order', $dto->toArray());
```

If the DTO has no `toArray()`, use `$dto->jsonSerialize()`. This code runs at each call, also when the SDK does not send the event.

If a message has a placeholder, for example `Order {id} failed`, the SDK calls `__toString()` of the object for `{id}`. It does not do this for a model, a collection or a paginator. For an exception, the message gets its class and its message, with no stack trace.

## When Mothtrap is down

PHP sends on the thread of the app. Thus an error tracker that is down or slow can make the app slow. The SDK has these limits, in a web request, in a queue worker and in a command:

- It sends each batch one time. It never retries and never sleeps.
- One flush takes 2 seconds at most, for all its batches together. The connection takes 1 second at most.
- After a failed or slow flush, it starts an **outage pause** of 60 seconds (`outage_pause`). During the pause, it opens no connection and drops the new events. A capture then costs some microseconds.
- After the pause, one process sends one request, the probe. If the probe fails, the next pause starts at once. The other processes wait for the result.

The events of an outage are lost. The SDK keeps no copy on the disk.

| Answer | What the SDK does |
|---|---|
| `202` with a Mothtrap body, `422` | Done. The SDK never sends a rejected item again. It logs the code of the rejection one time. |
| A network error, a timeout, `408`, each `5xx` | Starts a pause. |
| A flush that takes more than 1 second, also when the server accepts it | Starts a pause. The log line says that the server is slow, and gives the time. |
| A `2xx` or a `3xx` with no Mothtrap body, for example the page of a proxy | Starts a pause. The SDK does not follow a redirect. |
| `401`, `403`, `404`, `405` with no Mothtrap error code | Starts a pause. |
| `401`, `403`, `404`, `405` with a Mothtrap error code | Turns off the SDK for 10 minutes and logs one error. |
| `429` | Drops the new events of the blocked types until the end of `Mothtrap-Rate-Limits` or `Retry-After`, 1 day at most. With no valid time, the block is 60 seconds. Logs one line. |
| `413` | Splits the batch in two halves one time. The halves share the 2 seconds of the flush. |
| `400`, `415` | Drops the batch and logs one error. |

If a failed answer has a `Retry-After` that is longer than the pause, the pause has that length. The maximum is 1 hour, or 1 day when the answer has a Mothtrap error code. The SDK reads 64 KiB at most of an answer.

When a pause ends, a process can have events from before the pause in its buffer. The SDK drops these events. Thus the server does not get all the old events at the moment that it works again.

`Client::deploy()` ignores the pause, because a person waits for the result.

### The log lines

The SDK never writes one line for each lost event. It writes these lines:

| Moment | Line | Written by |
|---|---|---|
| A pause, a turn-off or a rate limit starts | The host, the cause, the length and the number of events that this send lost | One process of all |
| The first dropped event of a worker or a command | The host, the cause, the end of the wait, and that this process drops its events | Each worker and each command |
| A worker sends events again | The number of events that this process dropped | Each worker that dropped events |
| A worker or a command ends | The number of events that this process dropped | Each worker and each command that dropped more than one event |
| The server rejects an event | The host, the code of the server and its message, one time for each code | Each worker and each command. The web requests write it one time in an hour |
| The buffer is full | The limits. After the next send, the number of events that this process dropped | Each worker and each command. The web requests write only the limits, one time in an hour |

No line has the number of events that all the processes lost together. A web request does not write a line for the events that it drops in a pause. Thus the line of the start is the only line of an outage that only web requests see.

**PHP-FPM.** The SDK sends after the end of the response. With the default settings of PHP-FPM, `error_log()` writes to the web server through the response, so a line after the end of the response is lost. The SDK keeps such a line in its folder in the temporary folder (see [The state store](#the-state-store)), and the next request writes it to the error log of the web server. The line has the time of the problem at its end. To see the line at once, set a log file in the pool:

```ini
php_admin_value[error_log] = /var/log/php/app.log
```

### The state store

In PHP-FPM, each request starts with no memory of the last one. Thus the processes share the pause through a store. The default store is the folder `mothtrap-<user id>` in the temporary folder of the system. Its files have no event and no key. They can have a log line of the SDK (see [The log lines](#the-log-lines)).

- The SDK uses the folder only when the user of the process owns it and no other user can open it. A symlink is not valid.
- If the store has a fault or is slow, each process keeps the pause in its own memory. The app sees no error. Under PHP-FPM, each request can then use the 2 seconds.
- Each container has its own temporary folder, so each container has its own pause.
- To end a pause or a turn-off by hand, remove the folder and restart the long-running processes.

To use another store, for example Redis, set `state_store` to a `StateStoreInterface`. The SDK calls that store only when it captures or sends an event. A request with no event makes no call, so a slow store does not slow it. The log lines stay in the folder. If the store can add a key only when it does not exist, also implement `AtomicStateStoreInterface`. Then exactly one process sends the probe.

### Queue workers and other long-running processes

In the `worker` mode, the SDK looks at the buffer at each new event. It sends when the buffer has 50 events or 1 MiB, or when its first event is 5 seconds old. A lower `max_buffer_items` or `max_buffer_bytes` also lowers these limits.

The SDK has no timer. If no new event comes, the events stay in the buffer until the process ends. Thus a daemon must call `flush()` when it is idle:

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

The automatic send can run in the middle of a job. A queue integration can move it to a safe moment:

```php
$client->holdAutoFlush();         // The SDK keeps the events in the buffer.
try {
    $job->run();
} finally {
    $client->releaseAutoFlush();  // Also after a job that throws.
}
$queue->remove($job);
$client->flush();                 // No job waits for this send.
```

Always release the hold in a `finally` block. Without the release, the automatic send stays off, and the SDK sends only at `flush()` and at the end of the process.

The buffer keeps its limits during the hold. When it is full, the SDK drops the new events. After a fork, the child process does not send the events of its parent.

### A web request

At the end of a request with events, the SDK first writes and closes the PHP session. Thus the next request of the same user does not wait for the session lock. Under PHP-FPM, it then ends the response with `fastcgi_finish_request()`. The worker stays busy during the send, but the user has the page. In another web server, the user waits for the send.

PHP runs the destructors of the last objects after the SDK. If a destructor writes to `$_SESSION`, that value is lost in a request with events, because the session is closed. PHP cannot open a session again after the response. If your app needs these values, set `flush_after_response` to `false`. Then the SDK does not close the session and does not end the response, and the user waits for the send.

### A DNS server that does not answer

With PHP 8.3 or later, `ext-curl` and libcurl 7.87 or later, a DNS server with no answer costs 1 second. PHP has no option for this limit in the other cases:

- **PHP 8.2, or an older libcurl.** The pause starts after 1 second. The process then waits until the lookup ends. In a web server, it waits at the end of the request, after the response of PHP-FPM. A worker or a command waits at once, so that it can fork later.
- **No `ext-curl`.** The flush waits for the lookup.

The time limit of the lookup is in `/etc/resolv.conf`. By default, the wait is about 10 seconds for one DNS server and more for two servers. This wait occurs one time for each pause and for each process that was sending, not for each request. To make it shorter, set `options timeout:1 attempts:1` in `/etc/resolv.conf`.

## Troubleshooting

The SDK logs its problems with the prefix `[mothtrap]`. Under PHP-FPM, a line can come with the next request (see [The log lines](#the-log-lines)). In a web server, a setup problem such as a missing key is in the log one time in an hour.

| Error code | Cause | Fix |
|---|---|---|
| `missing_key`, `malformed_key` | No key, or not the key form. | Set `MOTHTRAP_KEY` to the server key. It starts with `mts_`, or with `rbs_` for a key from before the rename. |
| `invalid_key` | The key is unknown or rotated. | Copy the current server key from the Keys page. |
| `key_disabled` | The key is off. | Turn the key on, or use another key. |
| `key_in_query` | A server key in the URL. | Do not put the key in `MOTHTRAP_URL`. |
| `server_key_in_browser` | The request had an `Origin` header. | A PHP app does not send `Origin`. Look for a proxy that adds it. |
| `unknown_version`, or a `404` with no Mothtrap error code | The server is older than v0.4.0, or the URL is wrong. | Upgrade Mothtrap, or correct `MOTHTRAP_URL`. |
| "Outage pause of 60 seconds for ..." | The server was down, slow, or behind a proxy that gave its own answer. The line has the cause. | Correct the cause. The SDK sends again after the pause (see [When Mothtrap is down](#when-mothtrap-is-down)). |
| "This process drops its events for ..." | A worker or a command had an event during a pause, a turn-off or a rate limit. The line has the cause and the end of the wait. | Correct the cause. The next run after the end of the wait sends again. |
| "Rate limit of ..." | The key is over its limit. | Raise the limit of the key, or lower `sample_rate`. |
| "The key has a space or a control character" | The value of `MOTHTRAP_KEY` has a line break or a space inside. | Copy the server key again. |
| "The buffer is full" | The process made more events than `max_buffer_items` or `max_buffer_bytes` before a send. | Call `Mothtrap::flush()` more often, or raise the limit. |
| "The URL must start with https://" | `MOTHTRAP_URL` uses `http://` for a host that is not internal. | Use `https://`, or an internal host name (see [HTTPS and internal hosts](#https-and-internal-hosts)). |
| A PHP warning makes no breadcrumb and no event | The app or its framework installed an error handler before `init()`. PHP does not tell its error types, so the SDK installs none. The SDK writes no log line about this. | Set `error_types` to the types of that handler (see [Quick start](#quick-start)). |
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
| Static analysis (level max), with PHP 8.4 or later | `vendor/bin/phpstan analyse` |
| Version and CHANGELOG | `php scripts/check-version.php` |
| Contract suite | `node .mothtrap-protocol/contract/runner/run.mjs --root .` |

The contract suite runs the `php-plain` driver of `contract/drivers/` against the scenarios of the pinned protocol tag. To test against a local checkout of mothtrap-protocol, set `MOTHTRAP_PROTOCOL_DIR` to its folder for the tests, and run its runner with `--root .`.

[`docs/RELEASING.md`](docs/RELEASING.md) describes the release to Packagist.

## License

MIT. See [LICENSE](LICENSE).
