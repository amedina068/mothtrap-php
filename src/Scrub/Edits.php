<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * The changes of one rule to a text, in the order of the text.
 *
 * @internal
 */
final class Edits
{
    private string $output = '';

    private int $copied = 0;

    public function __construct(private readonly string $text) {}

    public function replace(int $start, int $end, string $new): void
    {
        $this->output .= ($start > $this->copied ? substr($this->text, $this->copied, $start - $this->copied) : '') . $new;
        $this->copied = $end;
    }

    public function finish(): string
    {
        return $this->output === '' ? $this->text : $this->output . substr($this->text, $this->copied);
    }
}
