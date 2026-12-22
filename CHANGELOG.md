# Changelog

All notable changes to `mothtrap/mothtrap-php` (formerly `rustybar/rustybar-php`) are in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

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
