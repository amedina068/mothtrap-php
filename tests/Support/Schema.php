<?php

declare(strict_types=1);

namespace Rustybar\Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;

/**
 * Validates batches against protocol/ingest-v1.schema.json of the pinned
 * rustybar-protocol tag. scripts/fetch-protocol.sh gets that tag.
 */
final class Schema
{
    private static ?Validator $validator = null;

    private const ID = 'https://github.com/amedina068/rustybar-protocol/raw/main/protocol/ingest-v1.schema.json';

    public static function path(): string
    {
        $path = ReferenceServer::protocolDir() . '/protocol/ingest-v1.schema.json';
        if (! is_file($path)) {
            Assert::fail('protocol/ingest-v1.schema.json is missing. Run scripts/fetch-protocol.sh.');
        }

        return $path;
    }

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            $validator = new Validator();
            $validator->resolver()?->registerFile(self::ID, self::path());
            $validator->setMaxErrors(5);
            self::$validator = $validator;
        }

        return self::$validator;
    }

    /**
     * @param  array<string, mixed>  $batch
     */
    public static function assertValidBatch(array $batch): void
    {
        self::assertValidJson((string) json_encode($batch, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Validates the JSON text of a batch, as the server reads it.
     */
    public static function assertValidJson(string $json): void
    {
        $batch = json_decode($json, true);
        $data = json_decode($json);
        $result = self::validator()->validate($data, self::ID);
        if (! $result->isValid()) {
            $errors = (new ErrorFormatter())->format($result->error());
            Assert::fail('The batch does not match the schema: ' . json_encode($errors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n" . json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        Assert::assertTrue(true);
    }

    /**
     * Wraps one event in a batch and validates it.
     *
     * @param  array<string, mixed>  $event
     */
    public static function assertValidEvent(array $event): void
    {
        self::assertValidBatch([
            'sent_at' => '2026-12-16T10:00:00.000Z',
            'sdk' => ['name' => 'rustybar.php', 'version' => '0.1.0'],
            'items' => [['type' => 'event', 'id' => '00000000-0000-4000-8000-000000000001', 'data' => $event]],
        ]);
    }
}
