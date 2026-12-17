<?php

/**
 * Router for the PHP built-in dev server so it behaves like Apache + .htaccess:
 * serve existing files directly, otherwise hand everything (including paths
 * with a file extension such as /api-docs.json) to the front controller.
 *
 * Usage: php -S localhost:8000 -t public public/router.php
 */

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$requestUri = is_string($requestUri) ? $requestUri : '/';
$path = parse_url($requestUri, PHP_URL_PATH) ?: '/';
$file = __DIR__ . $path;

if ($path !== '/' && is_file($file)) {
    return false; // let the built-in server serve the static file
}

require __DIR__ . '/index.php';
