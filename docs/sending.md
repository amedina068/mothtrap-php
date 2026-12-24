# Sending

## Outages

The SDK sends each batch one time. It never retries, and it keeps no copy on the disk.

| Answer | What the SDK does |
|---|---|
| `202` with a Mothtrap body, `422` | Done. It logs the code of a rejected event one time. |
| A network error, a timeout, `408`, each `5xx` | Starts an outage pause. |
| A flush of more than 1 second, also when the server accepts it | Starts an outage pause. |
| A `2xx` or `3xx` with no Mothtrap body, for example the page of a proxy | Starts an outage pause. It does not follow a redirect. |
| `401`, `403`, `404`, `405` with no Mothtrap error code | Starts an outage pause. |
| `401`, `403`, `404`, `405` with a Mothtrap error code | Turns off for 10 minutes and logs one error. |
| `429` | Drops the new events until the end of `Mothtrap-Rate-Limits` or `Retry-After`, 1 day at most. With no valid time, the wait is 60 seconds. |
| `413` | Splits the batch in two halves one time. |
| `400`, `415` | Drops the batch and logs one error. |

- During a pause, the SDK opens no connection and drops the new events. It also drops the events that were in the buffer before the pause.
- After a pause, one process sends one request. If it fails, the next pause starts.
- If an answer has a longer `Retry-After`, the pause has that length. The maximum is 1 hour, or 1 day when the answer has a Mothtrap error code.

## Log lines

The SDK does not write one line for each lost event.

| Moment | Who writes the line |
|---|---|
| A pause, a turn-off or a rate limit starts | One process of all |
| The first dropped event | Each worker and each command. A web request writes no line. |
| The server is back | Each worker that dropped events, with their number |
| The process ends | Each worker and each command that dropped more than one event, with their number |
| The server rejects an event | Each worker and each command, one time for each code. The web requests write it one time in an hour. |
| The buffer is full | Each worker and each command. The web requests write it one time in an hour. |

Under PHP-FPM, a line after the end of the response can be lost, so the next request writes it. To see the line at once, set a log file in the pool:

```ini
php_admin_value[error_log] = /var/log/php/app.log
```

If you set `logger` under PHP-FPM, use a logger that writes to a file.

## The state store

All PHP processes of one user share the pause, the turn-off and the rate limits. The default store is the folder `mothtrap-<user id>` in the temporary folder of the system. Its files have no event and no key.

- Each container has its own temporary folder, so each container has its own pause.
- If the store has a fault, each process keeps the state in its own memory. The app gets no error.
- To end a pause by hand, remove the folder and restart the long-running processes.

To use another store, for example Redis, set `state_store` to a `StateStoreInterface`. If the store can add a key only when it does not exist, also implement `AtomicStateStoreInterface`. Then exactly one process sends the first request after a pause.

## Web requests

At the end of a request with events, the SDK closes the PHP session. Under PHP-FPM, it also ends the response with `fastcgi_finish_request()`. Then it sends.

CAUTION: If a destructor writes to `$_SESSION` at the end of a request with events, the value is lost. To keep it, set `flush_after_response` to `false`. Then the user waits for the send.

If a shutdown function of the app calls `exit()` or throws, the events still arrive. The events are lost in these cases:

- A shutdown function that the app registered before `init()` calls `exit()` after a fatal error.
- A shutdown function calls `exit()`, and then the destructor of a global object throws.
- A shutdown function has a fatal error, for example a full memory.

## Workers and commands

In the `worker` mode, the SDK sends when the buffer has 50 events or 1 MiB, or when its first event is 5 seconds old. It looks at the buffer only when a new event comes.

An automatic send can run in the middle of a job. A queue integration can move it to a safe moment:

```php
$client->holdAutoFlush();         // The SDK keeps the events in the buffer.
try {
    $job->run();
} finally {
    $client->releaseAutoFlush();  // Also after a job that throws.
}
$queue->remove($job);
$client->flush();                 // No job waits for this send.
```

CAUTION: Always release the hold in a `finally` block. If you do not, the automatic send stays off.

After a fork, the child process does not send the events of its parent.

## DNS

With PHP 8.3 or later, `ext-curl` and libcurl 7.87 or later, a DNS server that does not answer costs 1 second. In the other cases, the process waits until the lookup ends. By default, this is about 10 seconds for one DNS server, one time for each pause and each process.

To make this wait shorter, set `options timeout:1 attempts:1` in `/etc/resolv.conf`.
