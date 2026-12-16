<?php

declare(strict_types=1);

set_exception_handler(static function (Throwable $error): void {
    echo 'previous handler ran: ' . $error->getMessage();
});

require __DIR__ . '/bootstrap.php';

throw new RuntimeException('with a previous handler');
