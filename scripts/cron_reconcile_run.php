<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Enable writes for the scheduled run.
$argv[] = '--apply';

require __DIR__ . '/cron_reconcile.php';
