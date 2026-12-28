<?php

declare(strict_types=1);

namespace Mothtrap;

use Closure;
use Composer\Autoload\ClassLoader;
use InvalidArgumentException;
use Mothtrap\Http\HttpClientInterface;
use Mothtrap\Scrub\Keys;
use Mothtrap\Transport\SendState;
use Mothtrap\Transport\StateStoreInterface;
use Mothtrap\Transport\TransportInterface;
use ReflectionClass;

/**
 * The options of the SDK. README.md lists each option.
 *
 * @phpstan-type BeforeSend Closure(array<mixed>, ?\Throwable): (array<mixed>|null)
 * @phpstan-type BeforeBreadcrumb Closure(array<string, mixed>): (array<string, mixed>|null)
 */
final class Options implements \JsonSerializable
{
    public const DEFAULT_HEADERS = [
        'Accept', 'Accept-Language', 'Content-Type', 'Content-Length', 'Host', 'Origin',
        'Referer', 'User-Agent', 'X-Request-Id',
    ];

    /**
     * The names of all the options.
     *
     * @internal
     */
    public const NAMES = [
        'url', 'key', 'enabled', 'environment', 'release', 'dist', 'server_name', 'sample_rate',
        'before_send', 'before_breadcrumb', 'ignore_exceptions', 'ignore_messages', 'ignore_transactions',
        'ignore_loggers', 'min_level', 'tags', 'debug', 'max_breadcrumbs',
        'send_user_email', 'send_user_ip', 'in_app_include', 'in_app_exclude', 'context_lines',
        'include_frame_vars', 'attach_stacktrace', 'request_body', 'request_headers', 'timeout',
        'connect_timeout', 'mode', 'outage_pause', 'max_buffer_items', 'max_buffer_bytes',
        // These two have no effect: PHP never retries. They stay valid until version 1.0.0.
        'max_retries', 'max_retry_wait',
        'compress', 'project_root',
        'scrub', 'scrub_fields', 'scrub_allow', 'register_error_handlers', 'error_types', 'capture_error_types',
        'flush_after_response', 'transport', 'http_client', 'state_store', 'logger', 'sdk',
        'send_user_name', 'send_exception_properties', 'collect_request',
    ];

    public const REQUEST_BODY_POLICIES = ['never', 'small', 'always'];

    public const MODES = ['auto', 'request', 'worker'];

    /** The time limits of the app path (PROTOCOL.md, section 7), in seconds. */
    public const MAX_TIMEOUT = 2.0;

    public const MAX_CONNECT_TIMEOUT = 1.0;

    public readonly ?string $url;

    public readonly ?string $key;

    public readonly bool $enabled;

    public readonly string $environment;

    public readonly ?string $release;

    public readonly ?string $dist;

    public readonly ?string $serverName;

    public readonly float $sampleRate;

    /** @var BeforeSend|null */
    public readonly ?Closure $beforeSend;

    /** @var BeforeBreadcrumb|null */
    public readonly ?Closure $beforeBreadcrumb;

    /** @var list<class-string> */
    public readonly array $ignoreExceptions;

    /** @internal */
    public readonly Patterns $ignoreMessages;

    /** @internal */
    public readonly Patterns $ignoreTransactions;

    /** @internal */
    public readonly Patterns $ignoreLoggers;

    public readonly ?Level $minLevel;

    /** @var array<string, string> The tags of all events. */
    public readonly array $tags;

    /** True writes one log line for each event that does not go out. */
    public readonly bool $debug;

    public readonly int $maxBreadcrumbs;

    public readonly bool $sendUserEmail;

    public readonly bool $sendUserIp;

    public readonly bool $sendUserName;

    public readonly bool $sendExceptionProperties;

    public readonly bool $collectRequest;

    /** @var list<string> */
    public readonly array $inAppInclude;

    /** @var list<string> */
    public readonly array $inAppExclude;

    public readonly int $contextLines;

    public readonly bool $includeFrameVars;

    public readonly bool $attachStacktrace;

    public readonly string $requestBody;

    /** @var list<string> */
    public readonly array $requestHeaders;

    public readonly float $timeout;

    public readonly float $connectTimeout;

    public readonly string $mode;

    /** The length of the outage pause, in seconds. */
    public readonly float $outagePause;

    /** The buffer drops a new event when it has this many events. */
    public readonly int $maxBufferItems;

    /** The buffer drops a new event when its JSON has more bytes than this. */
    public readonly int $maxBufferBytes;

    public readonly bool $compress;

    public readonly ?string $projectRoot;

    public readonly bool $scrub;

    /** @var list<string> */
    public readonly array $scrubFields;

    /** @var list<string> */
    public readonly array $scrubAllow;

    public readonly bool $registerErrorHandlers;

    public readonly int $errorTypes;

    public readonly int $captureErrorTypes;

    /** True when the app gives error_types. See ErrorHandler. */
    public readonly bool $hasErrorTypes;

    public readonly bool $flushAfterResponse;

    public readonly ?TransportInterface $transport;

    public readonly ?HttpClientInterface $httpClient;

    public readonly ?StateStoreInterface $stateStore;

    /** @var (Closure(string): void)|null */
    public readonly ?Closure $logger;

    /** @var array{name: string, version: string, integrations: list<string>, packages: list<array{name: string, version: string}>} */
    public readonly array $sdk;

    /**
     * The old RUSTYBAR_* env names that the options read, because the
     * MOTHTRAP_* name was not set. The client logs one warning for each.
     *
     * @var list<string>
     */
    public readonly array $deprecatedEnv;

    /**
     * The values that the options cannot use. Each one costs one log line,
     * and the other options stay in effect.
     *
     * @internal
     *
     * @var list<string>
     */
    public readonly array $problems;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(#[\SensitiveParameter] array $options = [])
    {
        $unknown = array_diff(array_keys($options), self::NAMES);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown Mothtrap options: ' . implode(', ', $unknown) . '.');
        }

        $deprecated = [];
        $this->url = self::optionalString($options, 'url', self::fromEnv($options, 'url', 'URL', $deprecated));
        $this->key = self::optionalString($options, 'key', self::fromEnv($options, 'key', 'KEY', $deprecated));
        $this->enabled = self::bool($options, 'enabled', self::bool(['enabled' => Host::env('MOTHTRAP_ENABLED')], 'enabled', true));
        $this->debug = self::bool($options, 'debug', self::bool(['debug' => Host::env('MOTHTRAP_DEBUG')], 'debug', false));
        $this->environment = self::optionalString($options, 'environment', self::fromEnv($options, 'environment', 'ENVIRONMENT', $deprecated)) ?? 'production';
        $this->projectRoot = self::optionalString($options, 'project_root', self::guessProjectRoot());
        if (array_key_exists('release', $options)) {
            $this->release = self::optionalString($options, 'release', null);
        } else {
            $this->release = Release::detect($this->projectRoot);
            if (Release::usesDeprecatedEnv()) {
                $deprecated[] = 'RUSTYBAR_RELEASE';
            }
        }
        $this->deprecatedEnv = $deprecated;
        $this->dist = self::optionalString($options, 'dist', null);
        $this->serverName = self::optionalString($options, 'server_name', Host::ask(static fn(): string|false => gethostname()) ?: null);
        $this->sampleRate = max(0.0, min(1.0, self::float($options, 'sample_rate', 1.0)));
        $this->beforeSend = self::closure($options, 'before_send');
        $this->beforeBreadcrumb = self::closure($options, 'before_breadcrumb');
        /** @var list<class-string> $ignore */
        $ignore = self::stringList($options, 'ignore_exceptions');
        $this->ignoreExceptions = $ignore;
        $problems = [];
        $this->ignoreMessages = Patterns::read('ignore_messages', $options['ignore_messages'] ?? null, false, $problems);
        $this->ignoreTransactions = Patterns::read('ignore_transactions', $options['ignore_transactions'] ?? null, true, $problems);
        $this->ignoreLoggers = Patterns::read('ignore_loggers', $options['ignore_loggers'] ?? null, true, $problems);
        $this->minLevel = self::level($options['min_level'] ?? null, $problems);
        $this->tags = self::tags($options['tags'] ?? null, $problems);
        $this->problems = $problems;
        $this->maxBreadcrumbs = max(0, min(100, self::int($options, 'max_breadcrumbs', 50)));
        $this->sendUserEmail = self::bool($options, 'send_user_email', false);
        $this->sendUserIp = self::bool($options, 'send_user_ip', true);
        $this->sendUserName = self::bool($options, 'send_user_name', false);
        $this->sendExceptionProperties = self::bool($options, 'send_exception_properties', false);
        $this->collectRequest = self::bool($options, 'collect_request', true);
        $this->inAppInclude = self::stringList($options, 'in_app_include');
        $this->inAppExclude = self::stringList($options, 'in_app_exclude');
        $this->contextLines = max(0, min(5, self::int($options, 'context_lines', 5)));
        $this->includeFrameVars = self::bool($options, 'include_frame_vars', false);
        $this->attachStacktrace = self::bool($options, 'attach_stacktrace', false);
        $requestBody = self::optionalString($options, 'request_body', 'never') ?? 'never';
        if (! in_array($requestBody, self::REQUEST_BODY_POLICIES, true)) {
            throw new InvalidArgumentException('The option request_body must be never, small or always.');
        }
        $this->requestBody = $requestBody;
        $this->requestHeaders = self::stringList($options, 'request_headers');
        $this->timeout = max(0.1, min(self::MAX_TIMEOUT, self::float($options, 'timeout', self::MAX_TIMEOUT)));
        $this->connectTimeout = max(0.1, min(self::MAX_CONNECT_TIMEOUT, self::float($options, 'connect_timeout', self::MAX_CONNECT_TIMEOUT)));
        $mode = self::optionalString($options, 'mode', 'auto') ?? 'auto';
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('The option mode must be auto, request or worker.');
        }
        $this->mode = $mode;
        $this->outagePause = max(1.0, min(3600.0, self::float($options, 'outage_pause', SendState::PAUSE_SECONDS)));
        $this->maxBufferItems = max(1, self::int($options, 'max_buffer_items', 500));
        $this->maxBufferBytes = max(1, self::int($options, 'max_buffer_bytes', 5 * 1024 * 1024));
        $this->compress = self::bool($options, 'compress', true);
        $this->scrub = self::bool($options, 'scrub', true);
        $this->scrubFields = self::stringList($options, 'scrub_fields');
        $this->scrubAllow = self::stringList($options, 'scrub_allow');
        $this->registerErrorHandlers = self::bool($options, 'register_error_handlers', true);
        $this->errorTypes = self::int($options, 'error_types', E_ALL);
        $this->captureErrorTypes = self::int($options, 'capture_error_types', 0);
        $this->hasErrorTypes = isset($options['error_types']);
        $this->flushAfterResponse = self::bool($options, 'flush_after_response', true);
        $this->transport = self::instance($options, 'transport', TransportInterface::class);
        $this->httpClient = self::instance($options, 'http_client', HttpClientInterface::class);
        $this->stateStore = self::instance($options, 'state_store', StateStoreInterface::class);
        /** @var (Closure(string): void)|null $logger */
        $logger = self::closure($options, 'logger');
        $this->logger = $logger;
        $this->sdk = self::sdk($options['sdk'] ?? []);
    }

    /**
     * The options for var_dump(), print_r() and dd(). The key is hidden
     * (audit P6).
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $values = [];
        foreach (get_object_vars($this) as $name => $value) {
            $values[(string) $name] = $name === 'key' && $value !== null ? Scrubber::FILTERED : $value;
        }

        return $values;
    }

    /**
     * The options for json_encode(). The key is hidden (audit P6).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * Returns why the SDK must not use the key, or null when it can. A line
     * break in the key adds a header to the request. The text does not have
     * the key.
     */
    public function keyProblem(): ?string
    {
        return $this->key !== null && preg_match('/[\x00-\x20\x7f]/', $this->key) === 1
            ? 'The key has a space or a control character, for example a line break. Copy the server key again.'
            : null;
    }

    /**
     * The host of the URL, for a log line. The other parts can have a secret.
     */
    public function host(): string
    {
        $host = parse_url((string) $this->url, PHP_URL_HOST);

        return is_string($host) ? $host : 'the server';
    }

    /**
     * Returns why the SDK must not send to the URL, or null when the URL is
     * safe. The URL must start with https://, or with http:// for an
     * internal host (see isInternalHost()). The URL must have no user info
     * (audit P7).
     */
    public static function urlProblem(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return 'The URL is not valid. Set MOTHTRAP_URL to the base URL of the server, for example https://errors.example.com.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The URL has user info. Remove the user name and the password from MOTHTRAP_URL.';
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'https') {
            return null;
        }
        if ($scheme === 'http' && self::isInternalHost($parts['host'])) {
            return null;
        }

        return 'The URL must start with https://. The SDK accepts http:// only for an internal host: localhost, a name with no dot, *.test, *.internal, *.local, *.localhost, or a loopback or private IP address.';
    }

    /**
     * Tells if the host is internal, so that http:// is safe for it. The
     * check reads the URL text only. It does no DNS lookup.
     *
     * - Names: localhost, a name with no dot (a Docker Compose service),
     *   and a name that ends in .localhost, .test, .internal or .local.
     * - IPv4: 127.0.0.0/8, 10.0.0.0/8, 172.16.0.0/12 and 192.168.0.0/16.
     * - IPv6: ::1, fc00::/7, and an IPv4-mapped address of the IPv4 list.
     *
     * A link-local address (169.254.0.0/16, fe80::/10) is not internal,
     * because cloud metadata services use it.
     */
    private static function isInternalHost(string $host): bool
    {
        $host = strtolower($host);
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return self::isInternalIpv6(substr($host, 1, -1));
        }
        $absolute = str_ends_with($host, '.');
        if ($absolute) {
            $host = substr($host, 0, -1);
        }
        $labels = explode('.', $host);
        $last = $labels[count($labels) - 1];
        // curl reads 0x7f000001, 2130706433, 127.1 and 0177.0.0.1 as IPv4
        // addresses. Thus a host with a number as its last label is an IPv4
        // address in the dotted-decimal form, or it is refused.
        if (preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', $last) === 1) {
            if ($absolute || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                return false;
            }
            $bytes = inet_pton($host);

            return $bytes !== false && self::isInternalIpv4($bytes);
        }
        if (preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $host) !== 1) {
            return false;
        }
        if (count($labels) === 1) {
            // A trailing dot makes a name absolute. "ai." is a public
            // top-level domain, so a single label with a dot is refused.
            return $host === 'localhost' || ! $absolute;
        }

        return in_array($last, ['localhost', 'test', 'internal', 'local'], true);
    }

    /**
     * Tells if the 4 bytes of an IPv4 address are in 127.0.0.0/8,
     * 10.0.0.0/8, 172.16.0.0/12 or 192.168.0.0/16.
     */
    private static function isInternalIpv4(string $bytes): bool
    {
        if (strlen($bytes) !== 4) {
            return false;
        }
        $first = ord($bytes[0]);
        $second = ord($bytes[1]);

        return $first === 127
            || $first === 10
            || ($first === 172 && ($second & 0xF0) === 16)
            || ($first === 192 && $second === 168);
    }

    /**
     * Tells if an IPv6 address with no brackets is ::1, in fc00::/7, or an
     * IPv4-mapped address (::ffff:a.b.c.d) of an internal IPv4 address.
     */
    private static function isInternalIpv6(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        $bytes = inet_pton($address);
        if ($bytes === false || strlen($bytes) !== 16) {
            return false;
        }
        if ($bytes === inet_pton('::1')) {
            return true;
        }
        if ((ord($bytes[0]) & 0xFE) === 0xFC) {
            return true;
        }
        if (str_starts_with($bytes, str_repeat("\0", 10) . "\xFF\xFF")) {
            return self::isInternalIpv4(substr($bytes, 12));
        }

        return false;
    }

    /**
     * The effective mode: "request" sends at the end of the request, "worker"
     * also sends in batches while the process runs.
     */
    public function effectiveMode(): string
    {
        if ($this->mode !== 'auto') {
            return $this->mode;
        }

        return Sapi::isCli() ? 'worker' : 'request';
    }

    /**
     * True for a worker and for a command. Such a process has its own output,
     * and a person reads it.
     */
    public function isLongProcess(): bool
    {
        return $this->effectiveMode() === 'worker' || Sapi::isCli();
    }

    /**
     * The header names that the SDK sends, in lowercase.
     *
     * @return list<string>
     */
    public function allowedHeaders(): array
    {
        return array_values(array_unique(array_map(
            'strtolower',
            [...self::DEFAULT_HEADERS, ...$this->requestHeaders],
        )));
    }

    /**
     * True when scrub_fields has a name for an IP address, for example
     * ip_address or client_ip. Then no address of a user goes out.
     *
     * @internal
     */
    public function hidesIpAddress(): bool
    {
        foreach ($this->scrubFields as $word) {
            $name = Keys::split($word);
            // The first two are the rule of scrub_fields for each other key.
            if ($name !== '' && (str_contains('ip_address', $name) || str_contains('ipaddress', $name)
                || preg_match('~(?<![a-z])(?:ip(?![a-z])|ip_?addr|remote_?addr)~', $name) === 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads MOTHTRAP_<name>, else the old name RUSTYBAR_<name>, when the
     * option is not set. A read of the old name goes into $deprecated.
     *
     * @param  array<string, mixed>  $options
     * @param  list<string>  $deprecated
     */
    private static function fromEnv(array $options, string $option, string $name, array &$deprecated): ?string
    {
        if (array_key_exists($option, $options)) {
            return null;
        }
        $value = Host::env('MOTHTRAP_' . $name);
        if ($value !== null) {
            return $value;
        }
        $value = Host::env('RUSTYBAR_' . $name);
        if ($value !== null) {
            $deprecated[] = 'RUSTYBAR_' . $name;
        }

        return $value;
    }

    private static function guessProjectRoot(): ?string
    {
        if (! class_exists(ClassLoader::class)) {
            return null;
        }
        $file = (new ReflectionClass(ClassLoader::class))->getFileName();
        if ($file === false) {
            return null;
        }
        // vendor/composer/ClassLoader.php: the root is two folders up from vendor.
        $root = dirname($file, 3);

        return Host::ask(static fn(): bool => is_dir($root), true) ? $root : null;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function optionalString(array $options, string $name, ?string $default): ?string
    {
        if (! array_key_exists($name, $options)) {
            return $default;
        }
        $value = $options[$name];
        if ($value === null) {
            return null;
        }
        if (! is_scalar($value)) {
            throw new InvalidArgumentException("The option {$name} must be a string.");
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function bool(array $options, string $name, bool $default): bool
    {
        $value = $options[$name] ?? $default;
        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) $value;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function int(array $options, string $name, int $default): int
    {
        $value = $options[$name] ?? $default;
        if (! is_numeric($value)) {
            throw new InvalidArgumentException("The option {$name} must be a number.");
        }

        return (int) $value;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function float(array $options, string $name, float $default): float
    {
        $value = $options[$name] ?? $default;
        if (! is_numeric($value)) {
            throw new InvalidArgumentException("The option {$name} must be a number.");
        }

        return (float) $value;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private static function stringList(array $options, string $name): array
    {
        $value = $options[$name] ?? [];
        if (is_string($value)) {
            $value = $value === '' ? [] : explode(',', $value);
        }
        if (! is_array($value)) {
            throw new InvalidArgumentException("The option {$name} must be a list of strings.");
        }
        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $out[] = trim((string) $item);
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $problems
     */
    private static function level(mixed $value, array &$problems): ?Level
    {
        if ($value === null || $value === '' || $value instanceof Level) {
            return $value === '' ? null : $value;
        }
        $name = is_string($value) ? strtolower(trim($value)) : '';
        if (Level::tryFrom($name) === null && ! in_array($name, ['notice', 'alert', 'emergency'], true)) {
            $problems[] = 'The option min_level must be debug, info, warning, error, critical or fatal, so it has no effect.';

            return null;
        }

        return Level::fromLogLevel($name);
    }

    /**
     * @param  list<string>  $problems
     * @return array<string, string>
     */
    private static function tags(mixed $value, array &$problems): array
    {
        if ($value !== null && ! is_array($value)) {
            $problems[] = 'The option tags must be an array of names and values, so it has no effect.';
        }
        $tags = [];
        $position = 0;
        foreach (is_array($value) ? $value : [] as $name => $tag) {
            $position++;
            // For example an environment variable that is not set.
            if ($tag === null) {
                continue;
            }
            $name = (string) $name;
            if (! is_scalar($tag) || $name === '' || strlen($name) > 64) {
                $problems[] = "Tag {$position} of the option tags must have a name of 1 to 64 characters, and a text, a number or a boolean as its value. The SDK ignores this tag.";
            } else {
                $tags[$name] = is_bool($tag) ? ($tag ? 'true' : 'false') : (string) $tag;
            }
        }

        return $tags;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function closure(array $options, string $name): ?Closure
    {
        $value = $options[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_callable($value)) {
            throw new InvalidArgumentException("The option {$name} must be callable.");
        }

        return Closure::fromCallable($value);
    }

    /**
     * @template T of object
     *
     * @param  array<string, mixed>  $options
     * @param  class-string<T>  $type
     * @return T|null
     */
    private static function instance(array $options, string $name, string $type): ?object
    {
        $value = $options[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (! $value instanceof $type) {
            throw new InvalidArgumentException("The option {$name} must be an instance of {$type}.");
        }

        return $value;
    }

    /**
     * @return array{name: string, version: string, integrations: list<string>, packages: list<array{name: string, version: string}>}
     */
    private static function sdk(mixed $value): array
    {
        $sdk = [
            'name' => Version::SDK_NAME,
            'version' => Version::SDK_VERSION,
            'integrations' => [],
            'packages' => [['name' => 'composer:mothtrap/mothtrap-php', 'version' => Version::SDK_VERSION]],
        ];
        if (! is_array($value)) {
            return $sdk;
        }
        if (isset($value['name']) && is_string($value['name'])) {
            $sdk['name'] = $value['name'];
        }
        if (isset($value['version']) && is_string($value['version'])) {
            $sdk['version'] = $value['version'];
        }
        if (isset($value['integrations']) && is_array($value['integrations'])) {
            $sdk['integrations'] = array_values(array_filter($value['integrations'], 'is_string'));
        }
        if (isset($value['packages']) && is_array($value['packages'])) {
            foreach ($value['packages'] as $package) {
                if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                    $sdk['packages'][] = ['name' => $package['name'], 'version' => $package['version']];
                }
            }
        }

        return $sdk;
    }
}
