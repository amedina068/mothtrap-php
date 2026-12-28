# Privacy

This page has the rules of the scrubber and of the user fields. [Privacy defaults](../README.md#privacy-defaults) has the short list.

## The user

Your app decides which user fields go out. The SDK sends each field that you give to `setUser()`, to `Scope::setUser()` or in the `user` of `captureEvent()`.

| Field | Result |
|---|---|
| `id`, `email`, `username`, `name`, `ip_address` | They go out. A number, an object with `__toString()` and a backed enum become a string. Another object, for example a model or a collection, gives no field. |
| Your own fields, for example `plan`, `phone` or `team` | They go to `user.data`. A nested array has 3 levels at most. |
| A key of a credential, for example `password` or `api_token`, at each level | The value becomes `[Filtered]`. `scrub_allow` can keep the key. |
| A text with a credential, for example a card number or a `Bearer` token | This part of the text becomes `[Filtered]`. |
| An object, for example an Eloquent model, instead of the array | Only its id goes out. |
| An Eloquent model in one of your fields | Its class name and its key go out. |

- The rules for credentials apply to the user also with `scrub` set to `false`.
- Write a phone number with its country code, for example `+52 55 1234 5678`. A number of 13 digits with no `+` can look like a card number.
- If an integration finds the user, only the id goes out. `send_user_email` and `send_user_name` add the other fields. They have no effect on a user that your app gives.
- In a web request, the SDK adds the IP address of the visitor from `REMOTE_ADDR`, also when the app gives no user. If your app gives an `ip_address`, that address stays. A command has no address.
- With `send_user_ip` set to `false`, the SDK does not add the address. With a name such as `ip_address` in `scrub_fields`, no address goes out, also not the address that your app gives.
- After `setUser(null)`, the event has no user and no IP address of the user.
- `before_send` gets the final user and can change it.
- The Mothtrap server has its own rules, and it can filter a value of `user.data` again.

## Exceptions

The context `exception` has the code of an exception, when it is not 0, and the SQLSTATE of a database error.

With `send_exception_properties`, it also has the text, the numbers and the booleans of the public properties. The SDK never sends a property with the word `config`, `request`, `req`, `response`, `resp`, `headers`, `body`, `content`, `doc`, `history`, `args` or `kwargs` in its name. An exception class with its own `__debugInfo()` gives no properties.

## The request

- `Authorization`, `Cookie`, `Set-Cookie` and `Proxy-Authorization` go out only if you add them to `request_headers`.
- `X-Forwarded-For` goes out only with its name in `request_headers`.
- `Referer`, `Origin`, the request URL and the URL of a breadcrumb get the URL rules. A long part of the path becomes `[Filtered]`: 32 or more letters, digits, `-` and `_`, with one digit or more. A UUID stays.

## Keys that the scrubber filters

The value of a sensitive key becomes `[Filtered]`. Upper case, `-`, `_` and camel case make no difference, for example `dbPass`.

| Rule | Words |
|---|---|
| The key contains the word | `password`, `token`, `secret`, `session`, `cookie`, `signature`, `jwt`, `bearer`, `sessid`, `passphrase`, `credential`, `encryption_key`, `license_key`, `recovery_code`, `access_code`, `security_code`, `verification_code`, `passcode`, `otpcode`, `contrase` and more |
| The word is a whole part of the key, for example `otp_code` and `pin2` | `sig`, `otp`, `pin`, `sid`, `cvc`, `pass_code`, `pass_word`, `pass_phrase`, `cc_number` |
| A part of the key starts with the word, or no vowel follows the word, for example `dsn_url` and `userssnlast4` | `ssn`, `dsn` |
| The word is the last part of the key, for example `db_pass` | `pass`, `dbpass` |
| The word is the whole key, or the part after `.` or `[`, for example `user[code]` | `code`, `key`, `clave` |

These keys stay:

- `author` and its forms, for example `author_id`. A number of tokens or of sessions, for example `token_count`. `boarding_pass`, `status_code`, `cache_key` and `pass_rate`. `className`, `goodsName`, `assessId`, `authentic`, `possession`, `secretary` and `secretaria`.
- `code` after `country`, `currency`, `postal`, `zip`, `error`, `status` or `exception`, for example `country[code]`. `key` after `sort` and `cache`.
- `card` and `salt`. The rule for card numbers applies to their values.

`scrub_fields` adds words. `scrub_allow` keeps the exact name of a key, and `scrub_fields` wins over it. The rules for the values still apply to an allowed key. The Mothtrap server has its own rules, and it can filter the value again.

## Values that the scrubber filters

These rules apply to each text of the event: messages, tags, the transaction, the request, `extra`, the contexts, the breadcrumbs, `user.data` and the source lines.

- Email addresses and card numbers. In the user, a bare email address stays. The login in `https://login@host` or in `name:password@host` becomes `[Filtered]`.
- `Bearer` tokens, `Basic` credentials, JSON Web Tokens, Mothtrap keys, and bcrypt and Argon2 hashes.
- The password in `scheme://user:password@host`.
- AWS access key ids, Stripe keys and webhook secrets, GitHub tokens and Slack tokens.
- The secret in the webhook URL of a Microsoft Teams workflow (`sig`) or of Google Chat (`key` and `token`). This also applies in JSON text with `\u0026` in place of `&`, and when the URL is percent-encoded.
- OpenAI, Anthropic and Google keys, the `base64:` key of Laravel, and private keys in PEM form.
- The value after a sensitive key: `key=value`, `"key": "value"`, `'password' => 'x'`, `<password>x</password>` and `--password=x`.
- The value in `password: x`, when it has 6 or more characters with a letter and a digit. A token must have 16 or more characters. So `Invalid password: too short` stays.
- The value of a placeholder with a sensitive name, for example `{password}`.
- The sensitive keys of a text that is JSON, also when the JSON is cut or is in a JSON string.

If PCRE stops at one of its limits, the whole text becomes `[Filtered: the SDK could not scrub this text]`.

## What the scrubber does not find

- A secret with no known form, for example `the password is x`.
- An argument with no name in a command line, or a short option such as `-px`.
- A token of less than 32 characters in a URL path.

Remove these values in `before_send`.
