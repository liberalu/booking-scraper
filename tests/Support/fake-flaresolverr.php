<?php

declare(strict_types=1);

// Router for `php -S`: a FlareSolverr that answers every page with a titled
// non-book, and appends each requested URL to $FAKE_FLARE_LOG.

$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
header('Content-Type: application/json');

if (($body['cmd'] ?? null) !== 'request.get') {
    echo json_encode([
        'status' => 'ok',
        'session' => 'fake',
    ]);

    return;
}

$url = is_string($body['url'] ?? null) ? $body['url'] : '';
file_put_contents((string) getenv('FAKE_FLARE_LOG'), $url . "\n", FILE_APPEND | LOCK_EX);
time_nanosleep(0, 40_000_000);
echo json_encode([
    'status' => 'ok',
    'solution' => [
        'status' => 200,
        'url' => $url,
        'response' => '<html><head><title>Puodelis</title></head><body><h1>Puodelis</h1></body></html>',
        'headers' => [],
    ],
]);
