<?php

declare(strict_types=1);

// Served by tests/Auth/SessionStarterTest through PHP's built-in server: a page
// that behaves like the dashboard - opens the session (SessionStarter), reads
// it, optionally lets go of it (release=1), then keeps working for a while
// (slow=1) before answering.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Auth\SessionStarter;

SessionStarter::start(false);
$_SESSION['authenticated'] = true;

if (($_GET['release'] ?? '0') === '1') {
    SessionStarter::release();
}

if (($_GET['slow'] ?? '0') === '1') {
    sleep(3);
}

echo 'authenticated=' . (!empty($_SESSION['authenticated']) ? 'yes' : 'no');
