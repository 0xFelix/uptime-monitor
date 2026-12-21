<?php

declare(strict_types=1);

use UptimeMonitor\Web;

require dirname(__DIR__) . '/vendor/autoload.php';

Web::page();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && Web::checkCsrf()) {
    session_destroy();
}
Web::redirect('login.php');
