<?php

// Run as a CLI smoke test. The fixture accepts only a bounded, local exchange.
use Jiannei\LaravelHttp\Client\Factory;

require __DIR__.'/../../vendor/autoload.php';

$address = getenv('LARAVEL_HTTP_TEST_URL');
if (! preg_match('~^http://127\.0\.0\.1:[0-9]+$~D', (string) $address)) {
    throw new RuntimeException('Run tests/Integration/transport.py to start the loopback fixture.');
}

$factory = new Factory;
$client = $factory->baseUrl($address)->timeout(4)->withoutRedirecting()
    ->withOptions(['proxy' => ''])->withBasicAuth('old', 'secret')->withToken('test');
$response = $client->post('/json', ['item' => 42])->throw();
if ($response->status() !== 201 || $response['item'] !== 42 ||
    (string) $response->effectiveUri() !== $address.'/json' || $response->header('X-Case') !== 'json') {
    throw new RuntimeException('Unexpected JSON response, URI or headers.');
}

$stream = fopen('php://temp', 'w+');
fwrite($stream, "bytes\x00");
rewind($stream);
$response = $client->withBody($stream, 'application/octet-stream')->retry(2)->put('/stream');
if ($response->status() !== 204) {
    throw new RuntimeException('Stream retry failed.');
}

$sink = fopen('php://temp', 'w+');
$response = $client->sink($sink)->get('/download');
if ($response->status() !== 200 || ! is_resource($sink) || stream_get_contents($sink) !== 'ok' || $response->body() !== 'ok') {
    throw new RuntimeException('Retried download corrupted or closed the sink.');
}

echo "Loopback transport passed.\n";
