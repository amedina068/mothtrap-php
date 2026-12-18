<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;

/**
 * Validates batches against protocol/ingest-v1.schema.json of the pinned
 * mothtrap-protocol tag. scripts/fetch-protocol.sh gets that tag.
 */
final class Schema
{
    private static ?Validator $validator = null;

    /** The $id of the schema file. The protocol tag sets it. */
    private static ?string $id = null;

    public static function path(): string
    {
        $path = ReferenceServer::protocolDir() . '/protocol/ingest-v1.schema.json';
        if (! is_file($path)) {
            Assert::fail('protocol/ingest-v1.schema.json is missing. Run scripts/fetch-protocol.sh.');
        }

        return $path;
    }

    private static function id(): string
    {
        if (self::$id === null) {
            $schema = json_decode((string) file_get_contents(self::path()), true);
            $id = is_array($schema) ? ($schema['$id'] ?? null) : null;
            if (! is_string($id)) {
                Assert::fail('protocol/ingest-v1.schema.json has no $id.');
            }
            self::$id = $id;
        }

        return self::$id;
    }

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            $validator = new Validator();
            $validator->resolver()?->registerFile(self::id(), self::path());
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
        $result = self::validator()->validate($data, self::id());
        if (! $result->isValid()) {
            $errors = (new ErrorFormatter())->format($result->error());
            Assert::fail('The batch does not match the schema: ' . json_encode($errors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n" . json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        Assert::assertTrue(true);
    }

    /**
     * Validates a batch with deploy items. The pinned schema validates it when
     * it has the deploy rules of protocol 1.2. Else the copy of these rules in
     * tests/Fixtures/deploy-1.2.schema.json validates it.
     *
     * @param  array<string, mixed>  $batch
     */
    public static function assertValidDeployBatch(array $batch): void
    {
        $pinned = json_decode((string) file_get_contents(self::path()), true);
        if (is_array($pinned) && is_array($pinned['$defs'] ?? null) && isset($pinned['$defs']['deploy'])) {
            self::assertValidBatch($batch);

            return;
        }
        $path = __DIR__ . '/../Fixtures/deploy-1.2.schema.json';
        $schema = json_decode((string) file_get_contents($path), true);
        $id = is_array($schema) && is_string($schema['$id'] ?? null) ? $schema['$id'] : '';
        $validator = new Validator();
        $validator->resolver()?->registerFile($id, $path);
        $validator->setMaxErrors(5);
        $json = (string) json_encode($batch, JSON_UNESCAPED_SLASHES);
        $result = $validator->validate(json_decode($json), $id);
        if (! $result->isValid()) {
            $errors = (new ErrorFormatter())->format($result->error());
            Assert::fail('The batch does not match the deploy schema: ' . json_encode($errors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n" . $json);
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
            'sdk' => ['name' => 'mothtrap.php', 'version' => '0.1.0'],
            'items' => [['type' => 'event', 'id' => '00000000-0000-4000-8000-000000000001', 'data' => $event]],
        ]);
    }
}
