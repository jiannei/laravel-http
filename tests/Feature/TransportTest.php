<?php

namespace Jiannei\LaravelHttp\Tests\Feature;

use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Response;
use RuntimeException;
use Symfony\Component\Process\Process;

function startTransportServer(string $logPath, array &$servers): string
{
    // Older PHP development servers cannot bind directly to port 0.
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (! $socket) {
        throw new RuntimeException($error);
    }
    $host = stream_socket_get_name($socket, false);
    fclose($socket);

    $server = new Process([
        getenv('LARAVEL_HTTP_TEST_PHP') ?: PHP_BINARY, '-S', $host, 'server.php',
    ], __DIR__.'/../fixtures', ['LARAVEL_HTTP_TEST_LOG' => $logPath]);
    $servers[] = $server;
    $server->start();

    $deadline = microtime(true) + 5;
    while (! ($probe = @stream_socket_client('tcp://'.$host, $errno, $error, 0.2))) {
        if (! $server->isRunning() || microtime(true) >= $deadline) {
            throw new RuntimeException('PHP test server did not start: '.$error."\n".$server->getErrorOutput());
        }
        usleep(10000);
    }
    fclose($probe);

    return 'http://'.$host;
}

beforeEach(function () {
    $this->servers = [];
    $this->log = tmpfile();
    $this->logPath = stream_get_meta_data($this->log)['uri'];
    $this->url = startTransportServer($this->logPath, $this->servers);
});

afterEach(function () {
    foreach ($this->servers ?? [] as $server) {
        $server->stop(1);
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

it('reports a real timeout before receiving response headers as a connection failure', function () {
    $response = runHttpFixture('transport', $this->url, 'timeout');

    expect($response['error'])->toBe(ConnectionException::class)
        ->and($response['recorded'])->toBe([[$this->url.'/timeout', null]])
        ->and(file($this->logPath, FILE_IGNORE_NEW_LINES))->toBe(['GET /timeout']);
});

it('sends a bounded pool with independent HTTP failure and retried download over loopback', function () {
    $response = runHttpFixture('transport', $this->url, 'pool');
    $log = file($this->logPath, FILE_IGNORE_NEW_LINES);
    sort($log);

    expect($response)->toBe(['file' => 'ok', 'missing' => 404])
        ->and($log)->toBe(['GET /download', 'GET /download', 'GET /missing']);
});

it('limits real in-flight pool requests across independent loopback servers', function (int $limit) {
    $urls = [
        $this->url,
        startTransportServer($this->logPath, $this->servers),
        startTransportServer($this->logPath, $this->servers),
    ];
    $responses = runHttpFixture('transport', $urls[0], 'concurrent', (string) $limit, $urls[1], $urls[2]);
    if (isset($responses['skip'])) {
        $this->markTestSkipped($responses['skip']);
    }

    expect(array_unique($urls))->toHaveCount(3)
        ->and($responses)->toBe(array_map(function ($url) {
            return [200, (string) parse_url($url, PHP_URL_PORT)];
        }, $urls))
        ->and(json_decode(file_get_contents($this->logPath), true))->toBe(['started' => 3, 'active' => 0, 'peak' => $limit]);
})->with([2, 1]);

it('retries stream uploads with the original body', function () {
    $response = runHttpFixture('transport', $this->url, 'stream');

    expect($response['status'])->toBe(204)
        ->and(file($this->logPath, FILE_IGNORE_NEW_LINES))->toBe(['PUT /stream', 'PUT /stream']);
});

it('sends only the bytes from the initial upload offset on both attempts', function (string $mode, string $stream) {
    $response = runHttpFixture('transport', $this->url, 'offset', $mode, $stream);
    $attempts = array_map('json_decode', file($this->logPath, FILE_IGNORE_NEW_LINES));

    expect($attempts)->toHaveCount(2)
        ->and(array_column($attempts, 'body'))->toBe(['payload', 'payload'])
        ->and(array_column($attempts, 'bytes'))->toBe([7, 7])
        ->and(array_column($attempts, 'status'))->toBe([503, 200])
        ->and($response['status'])->toBe(200);
    foreach ($attempts as $attempt) {
        expect($attempt->length)->toBeIn([null, '7']);
    }
})->with(['async', 'sync'])->with(['seekable', 'no-seek']);

it('replays each multipart stream from its own starting offset on the wire', function (string $mode) {
    $response = runHttpFixture('transport', $this->url, 'multipart', $mode);
    $parts = ['field' => 'form', 'first' => 'payload', 'pipe' => 'second', 'empty' => ''];
    $attempts = file($this->logPath, FILE_IGNORE_NEW_LINES);
    expect($response['status'])->toBe(200)->and($attempts)->toHaveCount(2);
    foreach ($attempts as $attempt) {
        expect(json_decode($attempt, true))->toBe($parts);
    }
})->with(['async', 'sync']);

it('retries a truncated 200 and publishes only a complete download', function (string $mode, string $route, string $handler) {
    $response = runHttpFixture('transport', $this->url, $route, $mode, $handler);
    if (isset($response['skip'])) {
        $this->markTestSkipped($response['skip']);
    }

    $recovers = $route === 'truncated';
    // cURL reports CURLE_PARTIAL_FILE (18) after the 200 headers and three bytes.
    $partial = [200, 3, 18];
    expect($response['result'])->toBe($recovers ? [Response::class, 200, 'complete'] : [ConnectionException::class, true])
        ->and($response['thrown'])->toBe($mode === 'sync' && ! $recovers)
        ->and($response['sink'])->toBe($recovers ? 'complete' : 'original')
        ->and($response['received'])->toBe($recovers ? [200] : [])
        ->and($response['transfers'])->toBe($handler === 'curl' ? [$partial, $recovers ? [200, 8, 0] : $partial] : [])
        ->and($response['when'][0] ?? null)->toBe([ConnectionException::class, true, 'original'])
        ->and(file($this->logPath, FILE_IGNORE_NEW_LINES))->toBe(['GET /'.$route, 'GET /'.$route]);

    if ($mode === 'batch') {
        expect($response['batch'])->toBe([
            'total' => 1,
            'pending' => 0,
            'failed' => 1,
            'callbacks' => [['catch', 'file', ConnectionException::class]],
        ]);
    }
})->with([
    'async recovery' => ['async', 'truncated'],
    'async exhaustion' => ['async', 'truncated-always'],
    'batch exhaustion' => ['batch', 'truncated-always'],
    'sync recovery' => ['sync', 'truncated'],
    'sync exhaustion' => ['sync', 'truncated-always'],
])->with(['curl', 'stream']);

it('writes only the final HTTP response to a retried download', function () {
    $response = runHttpFixture('transport', $this->url, 'download');

    expect($response['status'])->toBe(200)
        ->and($response['sinkOpen'])->toBeTrue()
        ->and($response['download'])->toBe('ok')
        ->and($response['body'])->toBe('ok')
        ->and(file($this->logPath, FILE_IGNORE_NEW_LINES))->toBe(['GET /download', 'GET /download']);
});
