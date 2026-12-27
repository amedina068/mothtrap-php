# Deploys

A deploy tells Mothtrap that a release went to an environment, and which commit it has. The server must be v0.6.0 or later.

Run this code from the deploy script, after the new release is live:

```php
use Mothtrap\Deploy;
use Mothtrap\GitInfo;
use Mothtrap\Mothtrap;

$client = Mothtrap::init(['register_error_handlers' => false]);

$result = $client->deploy(new Deploy(
    release: 'shop@2.4.0',
    environment: 'production',
    commit: GitInfo::detectCommit(__DIR__),
    repository: GitInfo::detectRepository(__DIR__),
    name: 'forge #123',
    url: 'https://forge.example.com/deployments/123',
));

echo $result->message, "\n";
exit($result->ok() ? 0 : 1);
```

`deploy()` sends one request and waits for the answer, also during an outage pause. It never throws. The buffered events stay in the buffer. `Mothtrap::deploy()` does the same with the global client.

## Fields

| Field of `Deploy` | Rule |
|---|---|
| `release` | Necessary. 1 to 200 characters. Use the value of the `release` option. |
| `environment` | Necessary. 1 to 64 characters. Use the value of the `environment` option. |
| `commit` | 7 to 40 hex characters. Send all 40 if you can. |
| `repository` | `owner/name`, for example `acme/shop`. Not a URL. It needs a `commit`. |
| `name` | 1 to 200 characters, for example the deploy tool and its run number. |
| `url` | The page of the deploy. It starts with `http://` or `https://` and has 2,048 characters or less. |
| `startedAt`, `finishedAt` | A `DateTimeInterface`. The server uses `finishedAt`, else `startedAt`, else the time of the request. |

If a value breaks a rule, the constructor of `Deploy` throws an `InvalidArgumentException`. An empty optional value is the same as no value.

## Git

`GitInfo` reads the git files and runs no shell command.

| Method | Returns |
|---|---|
| `GitInfo::detectCommit(?string $root)` | `MOTHTRAP_COMMIT`, else the full SHA of `.git/HEAD`. |
| `GitInfo::detectRepository(?string $root)` | `MOTHTRAP_REPOSITORY`, else the `origin` URL of `.git/config` as `owner/name`. |

With no `.git` folder and no variable, both methods return `null`. Then the deploy has no commit, and the server still accepts it.

## The result

| Field of `DeployResult` | Value |
|---|---|
| `ok()` | `true` when the server accepted the deploy. |
| `message` | One line for people, for example "The server accepted the deploy." |
| `code` | `null` on success, else a code of the next table. |
| `id` | The item id of the deploy. |

| `code` | Cause |
|---|---|
| `browser_key` | The key is a browser key (`mtp_` or `rbp_`). Use the server key. |
| `missing_url_or_key`, `invalid_url` | The URL or the key is empty, or the URL is not valid. |
| `malformed_key` | The key has a space or a control character, or the server refused its form. |
| `sdk_disabled` | The option `enabled` is `false`. |
| `unsupported_item_type` | The server is older than v0.6.0. |
| `item_type_not_allowed` | The server refused the key for deploys. |
| `invalid_item` | The server refused a value. The message has the cause. |
| `network_error` | The request did not reach the server. |
| `blocked`, `turned_off` | An earlier answer of the server blocks deploys, or it turned off the SDK. |
| Another code, for example `key_disabled` | The server refused the request. The message has the fix. |
