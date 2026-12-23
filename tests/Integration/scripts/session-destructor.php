<?php

declare(strict_types=1);

// PHP runs the destructor of a global object after the SDK, and then it saves
// the session. The arguments are the folder of the sessions and the option
// flush_after_response.

$transport = require __DIR__ . '/echo-transport.php';

final class LateWriter
{
    public function __destruct()
    {
        $_SESSION['late'] = 'yes';
    }
}

Mothtrap\Mothtrap::init(['release' => null, 'mode' => 'request', 'transport' => $transport, 'flush_after_response' => $argv[2] === 'on']);
session_save_path($argv[1]);
session_id('test');
session_start(['use_cookies' => false, 'cache_limiter' => '']);
$_SESSION['cart'] = 'full';
$late = new LateWriter();
if (($argv[3] ?? '') !== 'no event') {
    Mothtrap\Mothtrap::captureMessage('x');
}
