# Privacy

This page has the rules of the scrubber and of the user fields. [Privacy defaults](../README.md#privacy-defaults) has the short list.

## The user

`user` has `id` and the fields that your app adds, for example `plan`. A field that Mothtrap does not know goes to `user.data`, with these rules:

| Field | Rule |
|---|---|
| `email`, `work_email`, `correo` and similar names | They need `send_user_email`. |
| `name`, `username`, `first_name`, `last_name`, `full_name`, `nickname`, `apellidos` and similar names | They need `send_user_name`, at each level. |
| A name with the word `ip`, `ips`, `ipv4`, `ipv6`, `ip_address` or `remote_addr`, for example `last_login_ip` | It needs `send_user_ip`. |
| `phone`, `mobile`, `address`, `street`, `birthday`, `birth_date`, `dob`, `telefono` and similar names | The value becomes `[Filtered]`, unless `scrub_allow` has the name. |

- A nested `name` stays under `team`, `plan`, `company`, `organization`, `organisation`, `tenant`, `role`, `group`, `project`, `store`, `shop` and their plural forms.
- The key rules of the scrubber apply to these fields also with `scrub` set to `false`.
- If your app gives its own `data` in the user, only `email`, `name`, `username` and the IP address need their options there.

## Exceptions

The context `exception` has the code of an exception, when it is not 0, and the SQLSTATE of a database error.

With `send_exception_properties`, it also has the text, the numbers and the booleans of the public properties. The SDK never sends a property with the word `config`, `request`, `req`, `response`, `resp`, `headers`, `body`, `content`, `doc`, `history`, `args` or `kwargs` in its name. An exception class with its own `__debugInfo()` gives no properties.

## The request

- `Authorization`, `Cookie`, `Set-Cookie` and `Proxy-Authorization` go out only if you add them to `request_headers`.
- `X-Forwarded-For` goes out only with `send_user_ip`, or with its name in `request_headers`.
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

- Email addresses and card numbers.
- `Bearer` tokens, `Basic` credentials, JSON Web Tokens, Mothtrap keys, and bcrypt and Argon2 hashes.
- The password in `scheme://user:password@host`.
- AWS access key ids, Stripe keys and webhook secrets, GitHub tokens and Slack tokens.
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
