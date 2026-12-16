<?php

// Router script for `php -S`: echoes the request it got, or answers like the API when asked.
header('Content-Type: application/json');
if (($_SERVER['REQUEST_URI'] ?? '') === '/v1/emails/limited') {
    http_response_code(429);
    header('Retry-After: 7');
    header('X-Request-Id: req_live');
    echo json_encode(['error' => ['code' => 'rate_limited', 'message' => 'Slow down.']]);

    return;
}
echo json_encode([
    'data' => [],
    'next_cursor' => null,
    'echo' => [
        'method' => $_SERVER['REQUEST_METHOD'],
        'uri' => $_SERVER['REQUEST_URI'],
        'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        'idempotencyKey' => $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null,
        'body' => file_get_contents('php://input'),
    ],
]);
