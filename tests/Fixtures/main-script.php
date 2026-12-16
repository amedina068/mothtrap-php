<?php

declare(strict_types=1);

// Run by StacktraceBuilderTest in its own PHP process, so the trace ends at
// the main script.
require __DIR__ . '/../../vendor/autoload.php';

function fail_here(): never
{
    throw new RuntimeException('main script');
}

function call_it(): never
{
    fail_here();
}

try {
    call_it();
} catch (Throwable $error) {
    $builder = new Rustybar\Event\StacktraceBuilder(new Rustybar\Options(['release' => null]));
    echo json_encode($builder->fromThrowable($error));
}
