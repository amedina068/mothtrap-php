# Changelog

All notable changes to `mothtrap/mothtrap-php` (formerly `rustybar/rustybar-php`) are in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.10.0] - 2026-12-28

In short:

- The scrubber finds more secrets, for example the URL of a webhook and a private key with no END line.
- In the data that your app writes, `code` and `key` with a usual value now stay visible, for example `code: "E1234"`. Version 0.9.0 filtered all of them. A random value with small letters, capitals and digits is still `[Filtered]`, and also a hash of 32 or more characters.
- A large event keeps its small values, for example the id of an order. A long text becomes `[Truncated]` when the event has more than about 200,000 characters.
- Some methods of `Scrubber` are gone. If your code calls `Scrubber`, read "Removed".

If you use `mothtrap/mothtrap-laravel`, install its version 0.9.0. Version 0.8 of that package cannot use this version.

### Security

- The secret in the webhook URL of Slack, Discord, Telegram, Zapier, Make or Microsoft Teams could go out in a message or in a URL. It is now `[Filtered]`. This also applies to `sig`, `key` and `token` in the URL of a Microsoft Teams workflow or of Google Chat, when JSON text has `\u0026` in place of `&`.
- The scrubber finds more secrets in a text: GitLab tokens, the token of a Telegram bot, `Key (token)=(x)` in the message of a database, a short value in a header such as `X-Api-Key: k1`, and all the cookies of a `Cookie` header.
- A private key with no END line is now `[Filtered]` also when other text is between its lines, for example the time of a log. A text that only names the BEGIN line stays.
- If a request body is text in a form that no rule reads, for example CSV text, and it has a word such as `password`, the full body becomes `[Filtered]`.
- The scrubber reads the end of a long key. Before, a key with more than 200 characters could lose its last part, for example `_password`, and the value went out.

### Changed

- The scrubber now has the rules of the Mothtrap server. The tests run the cases of the server. The rules of version 0.9.0 that find more secrets stay.
- More data that is no secret stays: `true`, `null` and empty values, `token_type: "bearer"`, `max_tokens: 4096`, `session_driver: "redis"`, `code` and `key` in the data that your app writes when the value is no random text.
- An object with the name `auth` or `session` keeps its fields. Only its sensitive fields and its random values become `[Filtered]`. Before, the full object became `[Filtered]`.
- **An event with very much text now has a limit.** The rules read about 200,000 characters of an event, 50,000 more of its request body, 30,000 more of the other data of its request, and 12,000 of the long texts in a new breadcrumb. A text that does not fit becomes `[Truncated]`. The small values of `extra` and of the contexts stay. Before, an event with many long texts could use some seconds of a request.
- If a rule fails, the text becomes `[Filtered]`, and the event still goes out.
- An email address in a text still becomes `[Filtered]`. In the user, it still stays.
- A value in quotes keeps its quotes, for example `--token='[Filtered]'`.
- The user name in the login of a URL stays: `https://ana:[Filtered]@host`. If a token is in the place of the user, for example in `https://TOKEN:x-oauth-basic@github.com`, it becomes `[Filtered]`.
- A source line keeps its code, for example `$token = $this->token();`. The scrubber filters `password=x`, a text in quotes after a name such as `password`, the known tokens and the login in a URL.

### Removed

- `Scrubber::normalizeKey()`, `Scrubber::splitKey()`, `Scrubber::scrubWithUrls()` and the constants of `Scrubber` with words and patterns. `Scrubber::FILTERED` and `Scrubber::NOT_SCRUBBED` stay.

## [0.9.0] - 2026-12-24

### Changed

- **Look at each call of `setUser()` before you update.** Your app now decides which user fields go out. The SDK sends each field that you give: `id`, `email`, `username`, `name`, `ip_address`, and your own fields in `user.data`, for example `phone`. Before, the email, the names and the IP address disappeared with no notice, unless an option was on. A phone number, an address and a birth date became `[Filtered]`.
- The events of a web request have the IP address of the visitor, also when there is no user. `send_user_ip` is now `true` by default, and `false` turns the address off.
- `send_user_ip` does not send the header `X-Forwarded-For`. An app that needs it adds it to `request_headers`.
- A name such as `ip_address` in `scrub_fields` keeps each address of the user out.
- `send_user_email` and `send_user_name` act only on a user that an integration finds.
- If your app gives an `ip_address`, the IP address of the request no longer replaces it.
- `setUser(null)` removes the user from the next events. No integration adds another user or an IP address.
- An id that is a number becomes a string.
- The rules for credentials apply to all the fields of the user, also with `scrub` set to `false`. Passwords, tokens, API keys and card numbers become `[Filtered]`, also in nested fields.
- A bare email address in the user stays. The login in a URL, or in `name:password@host`, becomes `[Filtered]`, also when it looks like an email address.

### Added

- `setUser()` accepts an object, for example an Eloquent model. Only the id goes out. To send more fields, give an array.
- An Eloquent model in your own field of the user gives its class name and its key.
- `id`, `email`, `username` and `name` accept an object with `__toString()` and a backed enum, for example an id as a value object. If the value is another object, for example a model or a collection, the SDK omits the field.

## [0.8.1] - 2026-12-24

### Security

- A small JSON text can no longer use all the memory of a request. Before, JSON strings in JSON strings with about 24 levels (3 KB) became two times longer at each level, if the innermost text had a secret. If the scrubber makes such a string more than 4 times longer, the string becomes `[Filtered]`. Versions 0.6.0 to 0.8.0 have this fault. Update if your app adds texts of its users to the events.
- The scrubber also reads the value of a key that is not sensitive. Before, a secret in such a value stayed in the event, for example `url='https://host/?api_key=x&password=y'`, `{"url":"https:\/\/host\/?password=y"}` and JSON text in a JSON string.

### Fixed

- The events arrive when a shutdown function of the app calls `exit()` or throws. The SDK then sends them when PHP destroys its objects. Before, all the events of the process were lost. The exception of the shutdown function also makes an event.
- A memory limit error arrives when many small strings fill the memory. Before, the SDK had no memory to load one of its classes.
- An `E_USER_ERROR` or an `E_RECOVERABLE_ERROR` that ends the script makes an event, also with no `capture_error_types`. If a handler of the app handles the error, it makes no event. If the handler captures an `ErrorException` for it, there is one event.
- The scrubber keeps a number that starts with `20`, for example the date `2026-12-24 102030457`. No card starts with `20`.
- The scrubber keeps `className`, `businessName`, `processName`, `goodsName`, `adsNumber` and similar names. Before, `ssn` and `dsn` matched in the middle of a key. Now they match at the start of a part of the key, and in other places when no vowel follows, for example `userssn`, `ssn_last4` and `mysqldsnurl`.
- The scrubber keeps `authentic`, `authenticity`, `possession`, `assessId`, `secretary`, `secretaria`, `secretario` and `secretariat`. `secretary_token` stays filtered.
- If a log message has one of these names or values, its text can change, and Mothtrap can make a new issue one time.

## [0.8.0] - 2026-12-24

### Changed

- The context `exception` has the code of an exception, when it is not 0, and the SQLSTATE of a database error. If the app sets a context with this name, the values of the app win.
- A field of the user that the protocol does not know goes to `user.data`. Before, it disappeared. The names of a person, for example `first_name` and `profile.name`, need `send_user_name`. An IP address, for example `last_login_ip`, needs `send_user_ip`. A phone number, an address and a birth date become `[Filtered]`, unless `scrub_allow` has the name. The rules know English and Spanish names. The key rules of the scrubber apply to these fields also with `scrub` set to `false`.
- In the `data` that the app gives in the user, `email`, `name`, `username` and the IP address need the options `send_user_email`, `send_user_name` and `send_user_ip`. Before, only the same fields of `user` did.
- `send_exception_properties` never sends a property with the word `config`, `request`, `req`, `response`, `resp`, `headers`, `body`, `content`, `doc`, `history`, `args` or `kwargs` in its name, for example `responseBody`. `request_id` and `responseStatus` stay.
- `ignore_exceptions` also applies to the exception that `captureEvent()` gets as its second argument.
- The SDK reads `MOTHTRAP_ENABLED` when the option `enabled` is not set.
- The scrubber keeps `author`, `author_id`, `token_count`, `session_minutes`, `boarding_pass`, `country[code]`, `sort[key]` and similar names. An array and its JSON text have the same rules. The README section "Privacy defaults" has the full list.
- The scrubber filters `DBPass`, `access_code`, `security_code`, `verification_code`, `passcode`, `pass_code`, `pass_word`, `pass_phrase`, `otpcode`, `cc_number`, `cvc_check` and `cvc_code`. It also filters names with no separator, for example `accesskey` and `cardnumber`, and names with a number at the end, for example `pin2`.
- The SDK scrubs a long text before it cuts the text. Before, a cut in the middle of a secret hid the secret from the scrubber.
- The scrubber removes the password of a URL with escaped slashes, for example `https:\/\/user:password@host` in JSON text.
- In a request body that is JSON, the scrubber also filters a card that is a number, a secret or an email that is a key, and a private key in several strings.
- The scrubber keeps a UUID. Before, about 1 of 500 UUIDs had digits that pass the check of a card number, and these digits became `[Filtered]`.
- The scrubber keeps a time in milliseconds, for example `1766551234567`. Before, about 1 of 10 became `[Filtered]`, because its digits pass the check of a card number.
- The scrubber keeps the rules of a form in a source line, for example `'password' => 'required'`.
- If a log message has one of these names with a value, its text changes, and Mothtrap can make a new issue one time.

### Added

- The options `ignore_messages`, `ignore_transactions`, `ignore_loggers` and `min_level`. The README section "Choose what to report" describes them.
- The option `debug` (`MOTHTRAP_DEBUG`). It writes one log line for each event that does not go out, with the cause.
- The option `scrub_allow`: key names that the scrubber keeps. The rules for the values still apply.
- The option `tags`: tags for all events. `Client::reset()` keeps them.
- `Scope::getLevel()`.

## [0.7.0] - 2026-12-24

### Changed

- Mothtrap makes new issues one time after the upgrade. The old issues get no more events, so resolve them. This applies to these errors:
  - A PHP warning that an error handler turns into an `ErrorException`, because its first frame is now the place of the warning.
  - An exception of an anonymous class, because its type has no file path.
  - A fatal error with PHP 8.5 and later, because it has its stack.
- If the app installed its own error handler before `init()`, the SDK does not install one. PHP does not tell which error types the older handler wants. Before, the SDK called it for each type, and a handler that throws stopped the request. In such an app, a PHP warning makes no breadcrumb now, and `capture_error_types` has no effect. To use both handlers, set `error_types` to the types of your handler.
- `error_types` with the value `0` installs no error handler.
- The scrubber removes more secrets. The README section "Privacy defaults" has the full rules.
  - Tokens in free text: AWS access key ids, Stripe, GitHub, Slack, OpenAI, Anthropic and Google keys, the `base64:` key of Laravel, private keys in PEM form, and `Basic` credentials.
  - `password: x`, `'password' => 'x'` and `<password>x</password>` in free text, and an email address with `%40`.
  - Keys with the words `passphrase`, `credential`, `encryption_key`, `license_key`, `recovery_code`, `contrase`, `pass`, `cvc` and `clave`, and keys in camel case, for example `accessKey`.
- `captureEvent()` returns `null` for an event with no message and no exceptions, and logs one line. Before, it returned the id of an event that the server refused.

### Added

- The option `send_exception_properties`, off by default. It sends the public properties of an exception with text, a number or a boolean in the context `exception`. The SDK calls no method, no getter and no property hook.
- With PHP 8.5 and later, a fatal error has its stack, but not when the memory limit is the cause.
- The SDK logs one line for each cause when the server rejects an event.

### Fixed

- A PHP function that the host disables does not stop the app, for example `gethostname()`, `getmypid()`, `set_error_handler()` or `curl_exec()`. Before, `init()` could throw. If a cURL function is disabled, the SDK sends with streams.
- A full buffer costs little time. Before, the SDK built each event, and then it dropped the event. The cost of one event is also lower.
- An `ErrorException` of an error handler starts at the place of the PHP warning. Before, the frames of the error handler came first.
- An older error handler that returns nothing handled the error, as PHP defines it. Before, PHP wrote its own warning too.
- An exception of an anonymous class has a type with no file path, for example `RuntimeException@anonymous`.
- `Client::reset()` inside `withScope()` does not throw a `TypeError`.
- The scrubber reads the `fingerprint`, `message.template` and the source lines in `stacktrace` of a message.
- The README examples for Docker use port 8080, the port of the server.

## [0.6.0] - 2026-12-23

The serializer runs no code of the app. The README section "Objects in the data" has the result for each type of object. This release has breaking changes. It speaks protocol 1.3, as 0.5.0.

### Breaking changes

- An object with the interface `JsonSerializable`, `Arrayable` or `Jsonable` becomes its class name, for example a DTO, a `JsonResource`, a `Fluent` or a `MessageBag`. Before, the event had the result of `jsonSerialize()`, or of `toArray()` for an object in a collection. If the event needs the data, give the array to the SDK, for example `$dto->toArray()`. Models, collections, paginators, UUID and ULID objects and a Laravel `Stringable` still give their data.
- A model in a collection gives its attributes, as the database has them. Before, it gave the result of `toArray()`, with the accessors, the casts and the loaded relations.
- An attribute of a model with an accessor gives `[Accessor]`. An attribute with a cast class of the app gives `[Cast]`, and an attribute with an `encrypted` cast gives `[Encrypted]`. The accessor or the cast can hide the value of the database, and the SDK does not run it.
- A paginator gives its items. Before, it also gave the page numbers and the URLs.
- A model, a collection or a paginator that hides data with its own code becomes its class name, for example a model with its own `toArray()` or `getHidden()`. The README section "Objects in the data" has the list of the methods.
- An object of a class with its own `__debugInfo()` becomes its class name. Before, the event had its public properties, also the ones that `__debugInfo()` hides.
- A `LazyCollection` becomes its class name. Before, the SDK read its rows.
- A property with a `get` hook is not in the event.
- `Serializer::safely()` is removed. The serializer is always in that mode.

### Added

- The key rules of the scrubber apply to JSON text in the data, for example a JSON column of a model. Before, only `"key": "text"` in this text was filtered, and not a number, a list or an object.
- The scrubber filters the value of a command option with a sensitive name, for example `--password=x` and `--token x`. A sentence about an option stays, for example `The --token option is required`.

### Fixed

- A breadcrumb or an event with an object runs no query. Before, the SDK called `jsonSerialize()`, `count()` or the iterator of the object. With Laravel, `Log::debug('x', ['orders' => $orders])` ran the accessors and the queries of each model, also in a healthy request. A `LazyCollection` read the full table.
- An exception in a message placeholder, for example `Import failed: {e}`, gives its class and its message. Before, the message had the full stack trace.
- A lazy object of PHP 8.4 does not start.
- The rule of `$visible` applies to an Eloquent model. Before, only `$hidden` applied.
- If `__toString()` of an object in a message placeholder throws, the SDK sends the event with the class name of the object. Before, the event was lost.

## [0.5.0] - 2026-12-23

A Mothtrap server that is down or slow does not make the app slow. The SDK obeys the outage rules of the protocol tag `protocol-v1.3.2`. The README section "When Mothtrap is down" describes them. This release has breaking changes. It speaks protocol 1.3, as 0.4.0.

### Breaking changes

- The SDK never retries, also in a queue worker or in a command. The options `max_retries` and `max_retry_wait` stay valid but have no effect. The properties `Options::$maxRetries` and `Options::$maxRetryWait` are removed.
- One flush takes 2 seconds at most, for all its batches together. Before, each batch had 2 seconds, and a worker used 15 seconds for each batch. A `timeout` of more than 2 seconds becomes 2 seconds. A `connect_timeout` of more than 1 second becomes 1 second.
- A failed or slow flush starts an outage pause of 60 seconds. During the pause, the SDK drops the events.
- `401`, `403`, `404` and `405` with no Mothtrap error code start a pause. Before, they turned off the SDK for 10 minutes.
- If `before_send` throws, the SDK drops the event. Before, it sent the event without the changes of `before_send`.
- A full buffer drops the new event. Before, it dropped the oldest event. The constant `Client::MAX_BUFFER` is removed. The option `max_buffer_items` has its value, 500.
- The text rules of the scrubber apply to `extra`, the contexts, `user.data`, the frame arguments, the data of a breadcrumb, and the query, headers, cookies and body of a request. Before, only the key rules and the card rule applied to them.
- The default `state_store` is a private folder in the temporary folder of the system. Before, it was the memory of the process.
- The constructor of `HttpTransport` has no `$sleep` argument. The constant `HttpTransport::MAX_RETRY_SECONDS` is removed, because the SDK never retries.
- `Scrubber::scrub()` is removed. Use `Scrubber::scrubDeep()`, which also applies the text rules. `SendResult` has no `$attempts`, because each batch has one request.
- With `flush_after_response` set to `false`, the SDK also keeps the PHP session open. A value that a destructor puts into `$_SESSION` is lost in a request with events, unless this option is `false`. The README section "A web request" gives the cause.
- A key with a space or a control character inside turns off the SDK. Before, a line break in the key added a header to the request.
- `SendState::MAX_BLOCK_SECONDS` is now `SendState::MAX_WAIT_SECONDS`, with the value 86,400.
- An entry of `Mothtrap-Rate-Limits` keeps its value, up to one day. `Retry-After` has a maximum of 1 hour when the answer has no Mothtrap error code. Before, each block was 300 seconds at most.

### Added

- The option `outage_pause`: the length of the pause in seconds.
- The options `max_buffer_items` (500) and `max_buffer_bytes` (5 MiB).
- `Client::holdAutoFlush()` and `Client::releaseAutoFlush()`: a queue integration stops the automatic send during a job.
- `FileStateStore`, and the interface `AtomicStateStoreInterface` for a store that can add a key one time.
- `SendResult::$seconds`: the time of the request. The message of `DeployResult` warns when the server is slow.
- One log line for the start of a pause, of a turn-off and of a rate limit, with the number of events that the send lost. A worker or a command also writes one line at its first dropped event, one line when the server is back, and one line at its end. The README section "The log lines" has the list.
- Under PHP-FPM, a log line after the end of the response is not lost. The next request writes it. The line waits in the private folder, also with a custom `state_store`. A request with no event never calls that store.

### Fixed

- A DNS server that does not answer costs 1 second in place of 10, with PHP 8.3 or later and libcurl 7.87 or later. The README gives the time for the other cases.
- Without `ext-curl`, the SDK has one time limit for the whole request, a size limit for the headers, and does not follow a redirect. Before, slow headers had no time limit, and endless headers used all the memory.
- The SDK stops the read of an answer at 64 KiB and closes the connection.
- The SDK writes and closes the PHP session before the send. Before, the next request of the same user waited for the session lock.
- An event that the SDK must drop is not built. This applies to a pause, to a turn-off, to a rate limit and to a full buffer.
- The buffer and the breadcrumbs have a limit in bytes. The byte count of the buffer is correct after a drop. The SDK scrubs each breadcrumb one time, not one time for each event.
- When PCRE stops at a limit, the scrubber puts a fixed marker in place of the text. Before, the text became empty.
- A negative `Retry-After`, or one that is not a whole number or an HTTP date, is ignored. Before, a `429` with a negative value did not block.
- No PHP warning of the SDK reaches the error handler of the app, for example for a file that is missing. A handler that turns each warning into an exception, also for a call with `@`, does not stop the SDK or the shared pause.
- A capture during a send makes no event. Thus a logger that sends to Mothtrap makes no loop.
- An `exit()`, a fatal error or a stopped Fiber in `before_send` does not stop the SDK. Before, the SDK dropped each later event of the process.
- After a fork, the child process does not send the events of its parent.
- The exception handler of the app runs before the SDK opens a connection for the crash.
- The key is never in a log line, also when the HTTP library puts it in an error text.
- The card rule applies to all the parts of a URL, also to its fragment and to a query with no name.
- A stack of more than 250 frames is cut before the SDK reads its source lines.
- In a web server, the log line of a missing key or a bad URL comes one time in an hour, not one time in each request.

### Changed

- Tests: the contract suite and the schema tests use the `mothtrap-protocol` tag `protocol-v1.3.2` (`.protocol-ref`). The `php-plain` driver has the capabilities `app_path`, `outage_pause` and `shared_pause`. It has no `retry_*` scenario and no `idempotent_retry`.

## [0.4.0] - 2026-12-21

This release speaks protocol 1.3. It sends the links between exceptions as a tree. The events keep working with Mothtrap server v0.4.0 and later. A server of protocol 1.3 (v0.9.0 and later) shows the source of each link.

### Added

- Protocol 1.3: the list of exceptions is a tree with ids (`PROTOCOL.md`, section 10, "Linked exceptions and exception groups"). The caught exception has `mechanism.exception_id` 0. Each `getPrevious()` exception has the mechanism `type` `chained`, the `source` `previous`, its position as `exception_id` and the position of its parent as `parent_id`.
- The `php-plain` driver declares the capability `exception_source` and runs the scenario `exception_chain_source`.

### Changed

- The SDK speaks protocol 1.3. It sends the header `Mothtrap-Protocol: 1.3`. A server of protocol 1.2 or older drops the new mechanism fields and reads the list as a chain, as before.
- An event with one exception has no `source`, no `exception_id` and no `parent_id`. The list keeps the first 10 exceptions and adds each exception one time, as before.
- Tests: the contract suite and the schema tests use the `mothtrap-protocol` tag `protocol-v1.3.0` (`.protocol-ref`). Before, they used `protocol-v1.2.0`.

## [0.3.0] - 2026-12-18

This release adds deploys (protocol 1.2). A deploy needs Mothtrap server v0.6.0 or later. The events do not change, so the SDK keeps working with server v0.4.0 and later.

### Added

- `Client::deploy(Deploy $deploy): DeployResult` and `Mothtrap::deploy()` send a `deploy` item of protocol 1.2. The send is synchronous, in its own request. The result says if the server accepted the deploy, or gives the cause in one line. The README section "Send a deploy" gives the steps.
- `Mothtrap\Deploy` builds the item. Its constructor applies the rules of the schema: a commit SHA of 7 to 40 hex characters and a repository as `owner/name`. A bad value gives an `InvalidArgumentException` before a request.
- `Mothtrap\GitInfo` reads the full commit SHA of `.git/HEAD` (with `packed-refs`) and the `origin` repository of `.git/config`, with no shell command. `detectCommit()` and `detectRepository()` read `MOTHTRAP_COMMIT` and `MOTHTRAP_REPOSITORY` first.
- `SendResult::$protocol` has the protocol version of the server from a `202` or `422` answer.

### Changed

- The SDK speaks protocol 1.2. It sends the header `Mothtrap-Protocol: 1.2`. The events do not change, so a server of protocol 1.1 or 1.0 accepts them.
- The SDK refuses a deploy with a browser key (`mtp_` or `rbp_`) before it sends a request. A server older than v0.6.0 answers `unsupported_item_type` for a deploy. The result then says that deploys need Mothtrap server v0.6.0 or later.
- `Release::fromGit()` uses `GitInfo`. The release stays the short SHA of 7 characters.
- Tests: the contract suite and the schema tests use the `mothtrap-protocol` tag `protocol-v1.2.0` (`.protocol-ref`). Before, they used `protocol-v1.1.0`. The deploy tests validate each batch against the schema of the tag, and the copy `tests/Fixtures/deploy-1.2.schema.json` is removed.
- The branch alias of `main` is `0.3.x-dev`.

## [0.2.0] - 2026-12-17

rustybar is now Mothtrap. This release renames the package. The options and the behavior stay the same. The README section "Upgrade from rustybar-php 0.1" gives the steps.

### Added

- The key check and the scrubber accept the new key prefixes `mts_` (server) and `mtp_` (browser). The old prefixes `rbs_` and `rbp_` stay valid.

### Changed

- The package is `mothtrap/mothtrap-php`. Before, it was `rustybar/rustybar-php`. The repo is `amedina068/mothtrap-php`.
- The namespace is `Mothtrap\`. Before, it was `Rustybar\`. The entry point `Rustybar\Rustybar` is now `Mothtrap\Mothtrap`.
- The SDK name in each batch and in the `User-Agent` is `mothtrap.php`. The package in `sdk.packages` is `composer:mothtrap/mothtrap-php`.
- The environment variables are `MOTHTRAP_URL`, `MOTHTRAP_KEY`, `MOTHTRAP_ENVIRONMENT` and `MOTHTRAP_RELEASE`.
- The SDK speaks protocol 1.1. It sends the header `Mothtrap-Protocol: 1.1`. Before, it sent `Rustybar-Protocol: 1.0`. Protocol 1.1 changes only the names, so the server v0.4.0 accepts the new requests.
- The SDK reads the rate limits from `Mothtrap-Rate-Limits`.
- The SDK log lines have the prefix `[mothtrap]`. The key names in the state store start with `mothtrap.`. The note in `extra` of an event that the SDK cut to 1 MiB has the key `_mothtrap`.
- Tests: the contract suite uses the `mothtrap-protocol` tag `protocol-v1.1.0` (`.protocol-ref`), with the new scenarios `protocol_header` and `unsupported_type_legacy_header`. Before, it used `protocol-v1.0.3`.

### Deprecated

- The old environment variables `RUSTYBAR_URL`, `RUSTYBAR_KEY`, `RUSTYBAR_ENVIRONMENT` and `RUSTYBAR_RELEASE`. The SDK reads an old name when the new name is not set, and logs one warning for each old name. Version 1.0.0 removes them.
- The answer header `Rustybar-Rate-Limits`. The SDK reads it when the answer has no `Mothtrap-Rate-Limits`, for example from rustybar v0.4.0.

## [0.1.2] - 2026-12-17

### Changed

- The SDK accepts `http://` for more internal hosts: a name with no dot (a Docker Compose service name), `*.internal`, `*.local`, `*.localhost`, the private IPv4 ranges `10.0.0.0/8`, `172.16.0.0/12` and `192.168.0.0/16`, all of `127.0.0.0/8`, and `fc00::/7`. The check reads the URL text only. Link-local addresses (`169.254.0.0/16`, `fe80::/10`) and other forms of IPv4 addresses, for example `0x7f000001`, still need `https://`. The README section "HTTPS and internal hosts" gives the rules.

## [0.1.1] - 2026-12-16

This release fixes the PHP findings of the SDK security audit of 2026-12-16.

### Added

- `Client::reset()` goes back to the base scope and clears it. Use it at the start of each request in a long-running server (audit P17).

### Security

- The scrubber filters secret values in free text: email addresses, `Bearer` tokens, JSON Web Tokens, rustybar keys, bcrypt and Argon2 hashes, URL passwords and `key=value` pairs with a sensitive key. The free text is the exception messages, the messages, the breadcrumb messages, the message params, the tags, the transaction, a body string, the query values and the source lines (audit P1, P4, P15).
- New sensitive key words: `signature`, `jwt`, `bearer`, `sessid`, `dsn`, `sig`, `otp`, `pin`, `sid`, `code` and `key` (audit P3).
- A nested query parameter keeps its key name, for example `user[password]`, so the scrubber filters it (audit P2).
- The `Referer` and `Origin` headers get the URL rules. `X-Forwarded-For` needs `send_user_ip` or its name in `request_headers` (audit P3).
- The URL must start with `https://`, or `http://` for `localhost`, `127.0.0.1`, `::1` and `*.test`. A URL with user info is not valid. If the URL is not valid, the SDK logs one error and turns off. The curl client accepts only HTTP and HTTPS, and the stream client refuses other schemes (audit P7).
- `var_dump()`, `print_r()`, `dd()` and `json_encode()` of the options hide the key. The serializer shows the client, the options and the transport as their class name. The options and the HTTP headers are `#[\SensitiveParameter]` (audit P6).
- The serializer reads an Eloquent model through its attributes, with no hidden attribute. It does not call `jsonSerialize()` on a `Countable` object with more than 100 items, or on any object for a fatal error at shutdown (audit P8).
- A breadcrumb keeps a serialized copy of its data (audit P9).
- A capture inside `before_send`, a processor or a log handler is dropped, so it does not recurse (audit P10).
- `Retry-After` and a rate limit block for at most 300 seconds. The key names of the state store have a hash of the URL and the key (audit P11).
- The requests and waits of one batch take at most 15 seconds. The HTTP clients keep at most 64 KiB of an answer. The stream client stops the read at `timeout` (audit P12).
- The release from `.git/HEAD` accepts only a ref of the form `refs/...` with no `..`. A `gitdir` pointer must name a folder in a `.git` folder (audit P13).
- A JSON body that does not parse gets the key rules on its keys. A placeholder with a sensitive name is not filled. A token-like part of a URL path becomes `[Filtered]` (audit P4).

## [0.1.0] - not released

### Added

- The client, the scope and the global `Rustybar` entry point.
- `captureException`, `captureMessage` with templates, `captureEvent`, breadcrumbs, `configureScope` and `withScope`.
- Frames with the function that holds each line. PHP 8.4 closure names get a path relative to the project root.
- Source lines, in-app hints from `in_app_include` and `in_app_exclude`, and frame arguments as an option.
- The handlers for uncaught exceptions, PHP errors and fatal errors, with 16 KiB of reserved memory.
- The HTTP transport with curl or PHP streams, gzip, the retry rules, `Retry-After`, `Rustybar-Rate-Limits`, the split on `413` and the turn-off state.
- The serializer budget: depth 5, 1,024 characters, 100 keys, 1 MiB for each event.
- The privacy defaults: the header allow list, the body policy, the user fields and the scrubber.
- The release from `RUSTYBAR_RELEASE` or from `.git/HEAD`.
- `MemoryTransport` for the tests of an app.
