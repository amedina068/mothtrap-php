<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Starts the reference ingest server of the pinned mothtrap-protocol tag in a
 * Node process. scripts/fetch-protocol.sh gets that tag.
 */
final class ReferenceServer
{
    public const SERVER_KEY = 'mts_0123456789abcdef0123456789abcdef';

    public const BROWSER_KEY = 'mtp_fedcba9876543210fedcba9876543210';

    public const DISABLED_SERVER_KEY = 'mts_dddddddddddddddddddddddddddddddd';

    /** A server key from before the rename, with the prefix rbs_. */
    public const LEGACY_SERVER_KEY = 'rbs_0123456789abcdef0123456789abcdef';

    /** @var resource|null */
    private static $process = null;

    /** @var array<int, resource> */
    private static array $pipes = [];

    private static ?string $url = null;

    /**
     * The checkout of mothtrap-protocol: MOTHTRAP_PROTOCOL_DIR, else
     * .mothtrap-protocol/ in the root of this repo.
     */
    public static function protocolDir(): string
    {
        $dir = getenv('MOTHTRAP_PROTOCOL_DIR');

        return is_string($dir) && $dir !== '' ? $dir : __DIR__ . '/../../.mothtrap-protocol';
    }

    public static function contractDir(): ?string
    {
        $dir = realpath(self::protocolDir() . '/contract');

        return $dir !== false && is_dir($dir . '/node_modules/ajv') ? $dir : null;
    }

    /**
     * Returns the URL of the server. Skips the test when Node or the
     * dependencies of the reference server are missing.
     */
    public static function url(): string
    {
        if (self::$url !== null) {
            return self::$url;
        }
        $dir = self::contractDir();
        if ($dir === null) {
            Assert::markTestSkipped('Run scripts/fetch-protocol.sh to start the reference server.');
        }
        $process = proc_open(['node', $dir . '/server/cli.mjs', '--port', '0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            Assert::markTestSkipped('Node is not available.');
        }
        self::$process = $process;
        self::$pipes = $pipes;
        $line = fgets($pipes[1]);
        $data = is_string($line) ? json_decode($line, true) : null;
        if (! is_array($data) || ! is_string($data['url'] ?? null)) {
            Assert::fail('The reference server did not start: ' . stream_get_contents($pipes[2]));
        }
        register_shutdown_function(static function (): void {
            if (is_resource(self::$process)) {
                proc_terminate(self::$process);
            }
        });

        return self::$url = $data['url'];
    }

    public static function reset(): void
    {
        self::control('reset', []);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function configure(array $config): void
    {
        self::control('config', $config);
    }

    /**
     * @param  list<array<string, mixed>>  $faults
     */
    public static function faults(array $faults): void
    {
        self::control('faults', $faults);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function requests(): array
    {
        /** @var list<array<string, mixed>> */
        return self::get('requests');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function events(): array
    {
        /** @var list<array<string, mixed>> */
        return self::get('events');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function deploys(): array
    {
        /** @var list<array<string, mixed>> */
        return self::get('deploys');
    }

    /**
     * True when the checkout of mothtrap-protocol has protocol 1.2 or later,
     * so the reference server accepts deploy items.
     */
    public static function acceptsDeploys(): bool
    {
        $schema = json_decode((string) @file_get_contents(self::protocolDir() . '/protocol/ingest-v1.schema.json'), true);

        return is_array($schema) && is_array($schema['$defs'] ?? null) && isset($schema['$defs']['deploy']);
    }

    /** The control API of the reference server needs this header. */
    private const CONTROL_HEADER = 'mothtrap-control: 1';

    /**
     * @return array<mixed>
     */
    private static function get(string $path): array
    {
        $context = stream_context_create(['http' => ['method' => 'GET', 'header' => self::CONTROL_HEADER]]);
        $body = file_get_contents(self::url() . '/__control/' . $path, false, $context);
        $data = json_decode((string) $body, true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<mixed>  $body
     */
    private static function control(string $path, array $body): void
    {
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n" . self::CONTROL_HEADER, 'content' => json_encode($body === [] ? new \stdClass() : $body)]]);
        file_get_contents(self::url() . '/__control/' . $path, false, $context);
    }
}
