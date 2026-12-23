<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Http\ChunkDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChunkDecoderTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function bodies(): iterable
    {
        yield 'two chunks' => ["4;note=1\r\n{\"it\r\n8\r\nems\":[]}\r\n0\r\n\r\n", '{"items":[]}', true];
        yield 'a line end in a chunk' => ["6\r\na\r\nb\r\n\r\n0\r\n\r\n", "a\r\nb\r\n", true];
        yield 'uppercase hex' => ["A\r\n0123456789\r\n0\r\n\r\n", '0123456789', true];
        yield 'no last chunk' => ["3\r\nabc\r\n", 'abc', false];
        yield 'a chunk that stops' => ["a\r\nabc", 'abc', false];
        yield 'a size that is not hex' => ["3\r\nabc\r\nxyz\r\nabc\r\n", 'abc', true];
        yield 'a size line with no end' => [str_repeat('1', 5000), '', true];
        yield 'nothing' => ['', '', false];
    }

    #[DataProvider('bodies')]
    public function test_the_parts_from_the_socket_have_no_effect_on_the_body(string $data, string $body, bool $complete): void
    {
        foreach ([1, 2, 3, 7, 8192] as $length) {
            $decoder = new ChunkDecoder();
            $result = '';
            foreach ($data === '' ? [''] : str_split($data, $length) as $part) {
                $result .= $decoder->decode($part);
            }
            self::assertSame($body, $result, 'Parts of ' . $length . ' bytes.');
            self::assertSame($complete, $decoder->complete);
        }
    }
}
