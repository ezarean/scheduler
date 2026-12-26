<?php
/** "Connect with Microsoft": OAuth start (POST) and callback (GET). Logic in app/CalendarOAuth.php. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
CalendarOAuth::handle('microsoft');
