<?php

declare(strict_types=1);

/*
 * Router for bin/snapshot.php's private server (development only): serves public/assets/*,
 * storage/snapshots/*.html under /_snap/ and the layout check script (bin/snapshot-qa.js) as
 * /_snap/_qa.js, nothing else. Never used in production.
 */

$base = dirname(__DIR__);
$path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));

$types = [
    'css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'woff2' => 'font/woff2',
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'html' => 'text/html; charset=UTF-8', 'ico' => 'image/x-icon',
];

if ($path === '/_snap/_qa.js') {
    $file = $base . '/bin/snapshot-qa.js';
} elseif (str_starts_with($path, '/assets/') && !str_contains($path, '..')) {
    $file = $base . '/public' . $path;
} elseif (str_starts_with($path, '/_snap/') && !str_contains($path, '..')) {
    $file = $base . '/storage/snapshots/' . basename($path);
} else {
    http_response_code(404);
    echo 'not found';
    return true;
}

if (!is_file($file)) {
    http_response_code(404);
    echo 'not found';
    return true;
}
header('Content-Type: ' . ($types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
readfile($file);
return true;
