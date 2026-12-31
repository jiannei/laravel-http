<?php

// The built-in server resets PHP state between requests, so keep the attempt log per run.
$log = getenv('LARAVEL_HTTP_TEST_LOG');
$request = $_SERVER['REQUEST_METHOD'].' '.$_SERVER['REQUEST_URI'];

if ($request === 'GET /concurrent') {
    $file = fopen($log, 'r+');
    $update = function ($delta) use ($file) {
        flock($file, LOCK_EX);
        rewind($file);
        $state = json_decode(stream_get_contents($file), true) ?: ['started' => 0, 'active' => 0, 'peak' => 0];
        if ($delta !== 0) {
            if ($delta > 0) {
                $state['started']++;
            }
            $state['active'] += $delta;
            $state['peak'] = max($state['peak'], $state['active']);
            rewind($file);
            ftruncate($file, 0);
            fwrite($file, json_encode($state));
            fflush($file);
        }
        flock($file, LOCK_UN);

        return $state['started'];
    };

    // Give even an erroneously unlimited pool a chance to reach three. Never wait holding the lock.
    $started = $update(1);
    $deadline = microtime(true) + 0.25;
    while ($started < 3 && microtime(true) < $deadline) {
        usleep(5000);
        $started = $update(0);
    }
    $update(-1);
    fclose($file);
    echo $_SERVER['SERVER_PORT'];

    return;
}

$attempts = file($log, FILE_IGNORE_NEW_LINES);
$retry = in_array($request, $attempts, true);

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

    case 'POST /multipart':
        $parts = $_POST;
        foreach ($_FILES as $name => $file) {
            $parts[$name] = $file['error'] === UPLOAD_ERR_OK ? file_get_contents($file['tmp_name']) : null;
        }
        http_response_code($attempts ? 200 : 503);
        file_put_contents($log, json_encode($parts)."\n", FILE_APPEND);

        return;

    case 'PUT /offset':
        $body = file_get_contents('php://input');
        $status = $attempts ? 200 : 503;
        http_response_code($status);
        file_put_contents($log, json_encode([
            'status' => $status,
            'body' => $body,
            'bytes' => strlen($body),
            'length' => $_SERVER['CONTENT_LENGTH'] ?? null,
        ])."\n", FILE_APPEND);

        return;

    case 'GET /timeout':
        file_put_contents($log, $request."\n", FILE_APPEND);
        usleep(500000);

        return;

    case 'GET /truncated':
    case 'GET /truncated-always':
        header('Content-Length: 8');
        header('Connection: close');
        echo $retry && $request === 'GET /truncated' ? 'complete' : 'bad';
        break;

    case 'GET /download':
        http_response_code($retry ? 200 : 503);
        echo $retry ? 'ok' : 'long failure message';
        break;

    default:
        http_response_code(404);
}

file_put_contents($log, $request."\n", FILE_APPEND);
