<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

final class Report
{
    public static function run(): void
    {
        (new self())->build();
    }

    private function build(): void
    {
        // PHP cannot declare a function two times.
        eval('function twice() {} function twice() {}');
    }
}

Report::run();
