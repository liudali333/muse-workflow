<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (in_array($path, ['/api', '/api.php', '/notify', '/notify.php'], true)) {
    require __DIR__ . '/index.php';
    return true;
}
return false;
