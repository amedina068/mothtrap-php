<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

echo $undefinedVariable;
trigger_error('a user warning', E_USER_WARNING);
Mothtrap\Mothtrap::captureMessage('after the warning');
