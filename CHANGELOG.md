# Changelog

All notable changes to `rustybar/rustybar-php` are in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed

- Tests: the contract suite uses the `rustybar-protocol` tag `protocol-v1.0.6` (`.protocol-ref`). Before, it used `protocol-v1.0.3`. The SDK code does not change.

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
