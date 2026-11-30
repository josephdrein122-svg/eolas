<?php

declare(strict_types=1);

/**
 * Read-only viewer for sanitised OpenInterchange results.
 * It does not load credentials and it cannot send a SOAP request.
 */

$root = __DIR__;
$results = $root.'/results';
$requested = $_GET['run'] ?? '';

if (! is_string($requested) || $requested === '') {
    renderIndex($results);

    return;
}

if (preg_match('/^test-\\d{3}$/', $requested) !== 1) {
    http_response_code(404);
    echo 'That result is not available.';

    return;
}

$directory = realpath($results.'/'.$requested);
$resultsPath = realpath($results);

if ($directory === false || $resultsPath === false || ! str_starts_with($directory, $resultsPath.DIRECTORY_SEPARATOR) || str_contains($directory, DIRECTORY_SEPARATOR.'private')) {
    http_response_code(404);
    echo 'That result is not available.';

    return;
}

$report = $directory.'/report.html';

if (! is_file($report)) {
    http_response_code(404);
    echo 'That result has no saved report.';

    return;
}

header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
readfile($report);

function renderIndex(string $results): void
{
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    $items = '';

    foreach (array_reverse(glob($results.'/test-*', GLOB_ONLYDIR) ?: []) as $directory) {
        $name = basename($directory);

        if (preg_match('/^test-\\d{3}$/', $name) === 1) {
            $items .= '<li><a href="?run='.htmlspecialchars($name, ENT_QUOTES, 'UTF-8').'">'.htmlspecialchars($name, ENT_QUOTES, 'UTF-8').'</a></li>';
        }
    }

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>OpenInterchange results</title><link rel="stylesheet" href="report.css"></head><body><main><header><h1>OpenInterchange results</h1><p>Saved sanitised reports only. This page cannot send a request.</p></header><section><ul>'.$items.'</ul></section></main></body></html>';
}
