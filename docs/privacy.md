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

The SDK has the rules of the Mothtrap server. The tests of the SDK run the cases of the server. The SDK also keeps the rules that version 0.9.0 had, so it can filter more than the server.

The value of a sensitive key becomes `[Filtered]`. Upper case, `-`, `_` and camel case make no difference, for example `dbPass`.

| Rule | Words |
|---|---|
| The key contains the word | `password`, `token`, `secret`, `session`, `cookie`, `signature`, `jwt`, `bearer`, `sessid`, `passphrase`, `credential`, `encryption_key`, `license_key`, `recovery_code`, `access_code`, `security_code`, `verification_code`, `passcode`, `otpcode`, `contrase` and more |
| The word is a whole part of the key, for example `otp_code` and `pin2` | `sig`, `otp`, `pin`, `sid`, `cvc`, `pass_code`, `pass_word`, `pass_phrase`, `cc_number` |
| A part of the key starts with the word, or no vowel follows the word, for example `dsn_url` and `userssnlast4` | `ssn`, `dsn` |
| The word is the last part of the key, for example `db_pass` | `pass`, `dbpass` |
| The word is the whole key, or the part after `.` or `[`, for example `user[code]` | `clave`. In the request, also `code` and `key` |

These values stay:

- `true`, `false`, `null` and an empty value.
- The value of `author` and its forms, for example `author_id`. The values of `boarding_pass`, `status_code`, `cache_key`, `className`, `goodsName`, `possession`, `secretary` and `secretaria`.
- The value of a key that tells about a secret, when the value looks like no secret. Examples are `token_type: "bearer"`, `max_tokens: 4096`, `session_driver: "redis"` and `password_updated_at: "2026-12-24"`. If the value looks like a token, it becomes `[Filtered]`.
- In an object such as `session` or `auth`, the fields that are not sensitive. In these two objects, a random text of 16 or more characters also becomes `[Filtered]`, for example `login_web_59ba36` in the session. The value of a field that ends in `_id` stays, for example `payment_intent_id`.
- `code` and `key` in the data that your app writes, for example in `extra`. In the query, the body and the headers of a request they become `[Filtered]`, but not after names such as `country`, `currency`, `error` or `sort`. A random text of 16 or more characters and a hash of 32 or more characters also become `[Filtered]`. A random text has a small letter, a capital and a digit in no order. It can also have punctuation, for example `4/0AX4XfWhz…`. A UUID, a date and the name of a file are not random texts. In the data of an OAuth request, for example next to `grant_type`, `code` also becomes `[Filtered]`.
- The value of `card` and `salt`. The rule for card numbers applies to these values.

If the name of a context is a sensitive key, for example `password`, each field of the context becomes `[Filtered]`.

`scrub_fields` adds words. `scrub_allow` keeps the exact name of a key, and `scrub_fields` wins over it. The rules for the values still apply to an allowed key. The settings of the project on the server can filter more.

## Values that the scrubber filters

These rules apply to each text of the event: messages, tags, the transaction, the request, `extra`, the contexts, the breadcrumbs and `user.data`.

- Card numbers: 13 to 19 digits with a correct check digit. In the user, the number must also have the first digits and the length of a card brand.
- Email addresses. In the user, an email address stays.
- `Bearer` tokens, `Basic` credentials, JSON Web Tokens, Mothtrap keys, and bcrypt and Argon2 hashes.
- The login in a URL. In `scheme://user:password@host` the user stays. In `https://login@host` the full login becomes `[Filtered]`. If a token is in the place of the user, for example in `https://TOKEN:x-oauth-basic@github.com`, it also becomes `[Filtered]`. The password in `user:password@db.example.com` becomes `[Filtered]` too.
- AWS access key ids, Stripe keys and webhook secrets, GitHub and GitLab tokens, and Slack tokens.
- The secret in a webhook URL of Slack, Discord, Telegram, Zapier, Make, Microsoft Teams or Google Chat. This also applies in JSON text and when the URL is percent-encoded.
- OpenAI, Anthropic and Google keys, the `base64:` key of Laravel, and private keys in PEM form, also with no END line.
- The value after a sensitive key: `key=value`, `"key": "value"`, `'password' => 'x'`, `<password>x</password>`, `--password=x` and `--password x`.
- The value in `password: x`, when it looks like a secret. So `Invalid password: too short` stays.
- The value of a placeholder with a sensitive name, for example `{password}`.
- The sensitive keys of a text that is JSON, also when the JSON is cut or is in a JSON string.

A source line keeps its code. The SDK filters the known tokens, the login in a URL, `name=value` with no space around the `=`, and a text in quotes after a name such as `password`, for example `$password = 'x'` and `connect('password=x')`.

If PCRE stops at one of its limits, the whole text becomes `[Filtered: the SDK could not scrub this text]`. If a rule fails in another way, the text becomes `[Filtered]`. The event still goes out.

## The body of a request

The rules read JSON text, the fields of a form and the elements of XML. In another text body, for example CSV text, a secret can have a form that no rule reads. If such a body has a word such as `password`, the full body becomes `[Filtered]`. The scrubber also looks for the word in the part of the body that does not go out.

## The limit for one event

Your app waits while the rules read an event, so the rules read a limited number of characters:

| Part | Limit |
|---|---|
| The data that your app gives | 200,000 characters |
| The body of the request | 50,000 characters more |
| The other data of the request, for example the headers | 30,000 characters more |
| The long texts of a new breadcrumb | 12,000 characters |

Some characters need more work, so each one counts more than one time: `@`, `:`, `=` and long groups of digits. A text that does not fit becomes `[Truncated]`. The message, the exceptions and the tags come first. The contexts and `extra` come next, and their small values come before the large ones, so one large value does not remove the id of an order. The arguments of the calls come last. The request has its own limits, so a client cannot use the limit of your app.

A usual event is far below the limits. The rules also stop after 0.5 seconds of processor time.

## What the scrubber does not find

- A secret with no known form, for example `the password is x`.
- A login with no scheme before a host with no dot, for example `admin:x@proxy`. In the user, the scrubber finds such a login.
- A value in a table that is not a request body, for example in CSV text or in the `value` of an HTML field.
- An argument with no name in a command line, or a short option such as `-px`.
- A token of less than 32 characters in a URL path.

Remove these values in `before_send`.
