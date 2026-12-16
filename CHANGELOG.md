# Changelog

All notable changes to `rustybar/rustybar-php` are in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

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
