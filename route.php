<?php

declare(strict_types=1);

/*
 * Local development router for PHP's built-in web server.
 * Run from this directory with: php -S 127.0.0.1:8080 route.php
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? rawurldecode($path) : '/';
$relative = ltrim(str_replace('\\', '/', $path), '/');

// Never expose application configuration or PHP support files.
if ($relative !== '' && (
    str_starts_with($relative, 'config/')
    || str_starts_with($relative, 'includes/')
    || str_contains($relative, '..')
)) {
    http_response_code(404);
    return true;
}

if ($path === '/' || $path === '') {
    require __DIR__ . '/index.php';
    return true;
}

$file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
if (is_file($file)) {
    // Let the built-in server handle existing assets and PHP scripts.
    return false;
}

require __DIR__ . '/index.php';
return true;
