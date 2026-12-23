<?php

declare(strict_types=1);

// One PHP process after an outage pause. FileStateStoreTest starts many of
// them at the same time.

use Mothtrap\Transport\FileStateStore;
use Mothtrap\Transport\SendState;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

echo (new SendState(new FileStateStore($argv[1]), '', 1.0))->startSend() ? 'probe' : 'dropped';
