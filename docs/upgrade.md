# Upgrade

The [changelog](../CHANGELOG.md) has all the changes of each version.

## From 0.9 to 0.10

1. If your code calls `Scrubber`, look for `normalizeKey()`, `splitKey()`, `scrubWithUrls()` and the constants with words and patterns. This version does not have them.
2. If a test of your app compares a filtered text, run it. A value in quotes now keeps its quotes, for example `--token='[Filtered]'`.
3. `code` and `key` with a usual value now go out. If one of these values must not leave your app, add its name to `scrub_fields`.
4. If you use `mothtrap/mothtrap-laravel`, install its version 0.9.0. Version 0.8 requires version 0.9 of this package.

## From 0.8 to 0.9

CAUTION: Look at each call of `setUser()` before you update. The SDK now sends each field that you give, also the email, the names, the phone number and the IP address. Version 0.8 removed these fields or replaced them with `[Filtered]`, unless an option was on.

1. Find the calls of `setUser()`, and each `captureEvent()` with a `user`. Remove the fields that must not leave the app.
2. If you give an email only because of `send_user_email`, you can remove this option. It has no effect on `setUser()` now. This is also true for `send_user_name`.
3. The events of a web request now have the IP address of the visitor. If you do not want it, set `send_user_ip` to `false`.
4. If you need the header `X-Forwarded-For`, add it to `request_headers`. `send_user_ip` does not send it now.
5. If your code reads the user in `before_send`, expect the id as a string. A number was a number before.
6. If your id is an object, give it `__toString()`, or give its value. The SDK omits an id with no text. Before, all these users had the class name as their id.

## From 0.6 to 0.7 or later

1. Look for a call of `set_error_handler()` that runs before `init()`. If your app has one, the SDK installs no error handler, and `capture_error_types` has no effect. The SDK writes no log line about this.
2. If you want breadcrumbs or events for the PHP warnings of such an app, set `error_types`. See [Apps with their own error handler](../README.md#apps-with-their-own-error-handler).
3. Expect some new issues one time. These errors make a new issue: PHP warnings that a handler turns into an exception, fatal errors with PHP 8.5, and exceptions of an anonymous class. Resolve the old issues.
4. If your code uses the result of `captureEvent()`, accept `null` for an event with no message and no exceptions.

## From rustybar-php 0.1

`mothtrap/mothtrap-php` is the new name of `rustybar/rustybar-php`. Your server key stays the same.

1. Replace the package:

   ```sh
   composer remove rustybar/rustybar-php
   composer require mothtrap/mothtrap-php
   ```

2. Change the namespace `Rustybar\` to `Mothtrap\`. The class `Rustybar\Rustybar` is now `Mothtrap\Mothtrap`.
3. Rename `RUSTYBAR_URL`, `RUSTYBAR_KEY`, `RUSTYBAR_ENVIRONMENT` and `RUSTYBAR_RELEASE` to `MOTHTRAP_URL`, `MOTHTRAP_KEY`, `MOTHTRAP_ENVIRONMENT` and `MOTHTRAP_RELEASE`.

Until version 1.0.0, the SDK reads an old `RUSTYBAR_*` name when the `MOTHTRAP_*` name is not set. It logs one warning for each old name.
