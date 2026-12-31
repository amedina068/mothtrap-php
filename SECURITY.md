# Security policy

Only the latest release gets security fixes. If you use an older version, update first.

## Report a security problem

Do not open a public issue, a discussion or a pull request for a security problem. A public report shows the problem to attackers before a fix exists.

1. Open the [private report form](https://github.com/amedina068/mothtrap/security/advisories/new) of the main Mothtrap repo. It is also for the SDKs, the CLI and the protocol.
2. Write `mothtrap-php` in the title.
3. Put these items in the report:
   - The version of the SDK and of PHP.
   - The HTTP client, if it is not the default client.
   - The steps that show the problem.
   - The effect: what an attacker can read, change or send.
   - A fix, if you have one.

Do not put real events, real stack traces or real keys in the report. Use `example.com` and fake values.

## What happens next

One person maintains this project, so answers are not immediate. The maintainer replies in the advisory, prepares a fix in private and publishes a release. Then the advisory becomes public. It gives you credit, unless you ask to stay anonymous.

## How the SDK protects data

- The key goes only into the `Authorization` header. The SDK needs `https://` for a public host, and it does not follow a redirect.
- The output of `var_dump()`, `print_r()` and `json_encode()` does not show the key of the options.
- By default, the SDK sends no cookies, no `Authorization` header, no request body and no arguments of the calls. It sends the IP address of the visitor and the user fields that your app gives.
- The scrubber removes secrets before the event leaves the app. See [Privacy](docs/privacy.md).
