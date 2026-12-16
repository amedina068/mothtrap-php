<?php

declare(strict_types=1);

namespace Rustybar\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rustybar\Level;
use Rustybar\Serializer;
use stdClass;

final class SerializerTest extends TestCase
{
    public function test_it_stops_at_depth_five(): void
    {
        $value = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => 'deep']]]]]];

        self::assertSame(['a' => ['b' => ['c' => ['d' => ['e' => '[Truncated]']]]]], Serializer::value($value));
    }

    public function test_it_cuts_long_strings_to_1024_characters(): void
    {
        $out = Serializer::value(str_repeat('é', 5000));

        self::assertIsString($out);
        self::assertSame(1024, mb_strlen($out));
        self::assertStringEndsWith('...', $out);
        self::assertTrue(mb_check_encoding($out, 'UTF-8'));
    }

    public function test_it_keeps_100_keys_for_each_array(): void
    {
        $map = [];
        for ($i = 0; $i < 500; $i++) {
            $map['key' . $i] = $i;
        }
        $out = Serializer::value($map);

        self::assertCount(101, $out);
        self::assertSame('[400 more keys]', $out['...']);

        $list = Serializer::value(range(1, 300));
        self::assertCount(101, $list);
        self::assertSame('[200 more items]', $list[100]);
    }

    public function test_it_finds_recursion(): void
    {
        $node = new stdClass();
        $node->self = $node;

        self::assertSame(['__class' => 'stdClass', 'self' => '[Recursion]'], Serializer::value($node));
    }

    public function test_it_serializes_special_values(): void
    {
        $handle = fopen('php://memory', 'r');
        $out = Serializer::value([
            'enum' => Level::Error,
            'date' => new \DateTimeImmutable('2026-12-16T10:00:00+00:00'),
            'closure' => static fn() => 1,
            'nan' => NAN,
            'resource' => $handle,
            'exception' => new \RuntimeException('boom'),
            'json' => new class implements \JsonSerializable {
                public function jsonSerialize(): array
                {
                    return ['a' => 1];
                }
            },
        ]);

        self::assertSame('error', $out['enum']);
        self::assertSame('2026-12-16T10:00:00.000+00:00', $out['date']);
        self::assertSame('Closure', $out['closure']);
        self::assertSame('NAN', $out['nan']);
        self::assertSame('resource(stream)', $out['resource']);
        self::assertSame('RuntimeException: boom', $out['exception']);
        self::assertSame(['a' => 1], $out['json']);
    }

    public function test_a_failing_json_serializable_becomes_its_class_name(): void
    {
        $object = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \LogicException('no');
            }
        };

        self::assertStringEndsWith('@anonymous]', (string) Serializer::value($object));
    }

    public function test_a_very_large_object_graph_costs_little_memory(): void
    {
        // About 100 MB of data: 100 branches of 100 nodes, each with 10 KB.
        $graph = [];
        for ($i = 0; $i < 100; $i++) {
            $branch = [];
            for ($j = 0; $j < 100; $j++) {
                $branch[] = str_repeat('x', 10_000);
            }
            $graph[] = $branch;
        }
        $before = memory_get_usage();
        $out = Serializer::value($graph);
        $used = memory_get_usage() - $before;
        $json = (string) json_encode($out);

        self::assertLessThan(5 * 1024 * 1024, strlen($json));
        self::assertLessThan(10 * 1024 * 1024, $used);
        self::assertStringContainsString('[Truncated]', $json);
    }

    public function test_cut_keeps_short_text(): void
    {
        self::assertSame('short', Serializer::cut('short', 10));
        self::assertSame('abcdefg...', Serializer::cut(str_repeat('abcdefghij', 3), 10));
    }
}
