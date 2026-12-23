<?php

declare(strict_types=1);

namespace Mothtrap\Http;

/**
 * Decodes a chunked body (RFC 9112, section 7.1) in parts, as the parts come
 * from the socket. It reads each byte one time.
 *
 * @internal
 */
final class ChunkDecoder
{
    /** The line with the size of a chunk is short. A longer line is not valid. */
    private const MAX_LINE_BYTES = 1024;

    /** True after the last chunk, and after a line that is not valid. */
    public bool $complete = false;

    /** The start of a size line that is not complete. */
    private string $line = '';

    /** The bytes of the chunk that did not come yet. */
    private int $left = 0;

    /** The bytes of the line end after the chunk that did not come yet. */
    private int $lineEnd = 0;

    /**
     * Returns the bytes of the body in this part.
     */
    public function decode(string $data): string
    {
        $body = '';
        $position = 0;
        $length = strlen($data);
        while ($position < $length && ! $this->complete) {
            if ($this->left > 0) {
                $part = substr($data, $position, $this->left);
                $this->left -= strlen($part);
                $position += strlen($part);
                $body .= $part;
            } elseif ($this->lineEnd > 0) {
                $skipped = min($this->lineEnd, $length - $position);
                $this->lineEnd -= $skipped;
                $position += $skipped;
            } else {
                $end = strpos($data, "\n", $position);
                $this->line .= substr($data, $position, ($end === false ? $length : $end) - $position);
                $position = $end === false ? $length : $end + 1;
                if ($end !== false || strlen($this->line) > self::MAX_LINE_BYTES) {
                    $this->startChunk();
                }
            }
        }

        return $body;
    }

    private function startChunk(): void
    {
        $size = strtolower(trim(explode(';', $this->line, 2)[0]));
        $this->line = '';
        $this->left = preg_match('/^[0-9a-f]{1,8}$/D', $size) === 1 ? (int) hexdec($size) : 0;
        $this->lineEnd = 2;
        $this->complete = $this->left === 0;
    }
}
