# Contributing

You need PHP 8.2 or later with Composer, Node 22.12 or later, and git.

```sh
git clone https://github.com/amedina068/mothtrap-php.git
cd mothtrap-php
composer install
scripts/fetch-protocol.sh
```

`scripts/fetch-protocol.sh` clones the [mothtrap-protocol](https://github.com/amedina068/mothtrap-protocol) tag of `.protocol-ref` into `.mothtrap-protocol/`. The tests use its JSON Schema and its reference server.

| Check | Command |
|---|---|
| Tests | `vendor/bin/phpunit` |
| Format | `vendor/bin/pint --test` |
| Static analysis, with PHP 8.4 or later | `vendor/bin/phpstan analyse` |
| Version and changelog | `php scripts/check-version.php` |
| Contract suite | `node .mothtrap-protocol/contract/runner/run.mjs --root .` |

The contract suite runs the `php-plain` driver of `contract/drivers/` with the scenarios of the protocol. To run the tests with a local checkout of mothtrap-protocol, set `MOTHTRAP_PROTOCOL_DIR` to its folder.

[RELEASING.md](RELEASING.md) has the release steps.
