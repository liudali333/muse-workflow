<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/notify' || $path === '/notify.php') {
    require __DIR__ . '/notify.php';
    return;
}
require __DIR__ . '/api.php';
