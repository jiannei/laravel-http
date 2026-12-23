<?php

// The built-in server resets PHP state between requests, so keep the attempt log per run.
$log = getenv('LARAVEL_HTTP_TEST_LOG');
$request = $_SERVER['REQUEST_METHOD'].' '.$_SERVER['REQUEST_URI'];
$retry = in_array($request, file($log, FILE_IGNORE_NEW_LINES), true);

switch ($request) {
    case 'POST /json':
        if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test' ||
            ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json' ||
            file_get_contents('php://input') !== '{"item":42}') {
            http_response_code(400);

            return;
        }
        http_response_code(201);
        header('Content-Type: application/json');
        header('X-Case: json');
        echo '{"item":42}';
        break;

    case 'PUT /stream':
        if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/octet-stream' ||
            file_get_contents('php://input') !== "bytes\x00") {
            http_response_code(400);

            return;
        }
        http_response_code($retry ? 204 : 503);
        break;

    case 'GET /download':
        http_response_code($retry ? 200 : 503);
        echo $retry ? 'ok' : 'long failure message';
        break;

    default:
        http_response_code(404);
}

file_put_contents($log, $request."\n", FILE_APPEND);
