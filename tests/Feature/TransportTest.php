<?php

namespace Jiannei\LaravelHttp\Tests\Feature;

use RuntimeException;
use Symfony\Component\Process\Process;

beforeEach(function () {
    // Older PHP development servers cannot bind directly to port 0.
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (! $socket) {
        throw new RuntimeException($error);
    }
    $host = stream_socket_get_name($socket, false);
    fclose($socket);

    $this->url = 'http://'.$host;
    $this->log = tmpfile();
    $this->logPath = stream_get_meta_data($this->log)['uri'];
    $this->server = new Process([
        getenv('LARAVEL_HTTP_TEST_PHP') ?: PHP_BINARY, '-S', $host, 'server.php',
    ], __DIR__.'/../fixtures', ['LARAVEL_HTTP_TEST_LOG' => $this->logPath]);
    $this->server->start();

    $deadline = microtime(true) + 5;
    while (! ($probe = @stream_socket_client('tcp://'.$host, $errno, $error, 0.2))) {
        if (! $this->server->isRunning() || microtime(true) >= $deadline) {
            throw new RuntimeException('PHP test server did not start: '.$error."\n".$this->server->getErrorOutput());
        }
        usleep(10000);
    }
    fclose($probe);
});

afterEach(function () {
    if (isset($this->server)) {
        $this->server->stop(1);
    }
    if (isset($this->log)) {
        fclose($this->log);
    }
});

it('sends authenticated JSON over HTTP', function () {
    $response = runHttpFixture('transport', $this->url, 'json');

    expect($response['status'])->toBe(201)
        ->and($response['item'])->toBe(42)
        ->and($response['uri'])->toBe($this->url.'/json')
        ->and($response['header'])->toBe('json')
        ->and(file($this->logPath, FILE_IGNORE_NEW_LINES))->toBe(['POST /json']);
});

it('retries stream uploads with the original body', function () {
    $response = runHttpFixture('transport', $this->url, 'stream');

    expect($response['status'])->toBe(204)
        ->and(file($this->logPath, FILE_IGNORE_NEW_LINES))->toBe(['PUT /stream', 'PUT /stream']);
});

it('writes only the final HTTP response to a retried download', function () {
    $response = runHttpFixture('transport', $this->url, 'download');

    expect($response['status'])->toBe(200)
        ->and($response['sinkOpen'])->toBeTrue()
        ->and($response['download'])->toBe('ok')
        ->and($response['body'])->toBe('ok')
        ->and(file($this->logPath, FILE_IGNORE_NEW_LINES))->toBe(['GET /download', 'GET /download']);
});
