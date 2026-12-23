<?php

use Jiannei\LaravelHttp\Client\Factory;

require getcwd().'/vendor/autoload.php';

$client = (new Factory)->baseUrl($argv[1])->timeout(4)->withoutRedirecting()->withOptions(['proxy' => '']);

switch ($argv[2]) {
    case 'json':
        $response = $client->withBasicAuth('old', 'secret')->withToken('test')->post('/json', ['item' => 42]);
        echo json_encode([
            'status' => $response->status(),
            'item' => $response['item'],
            'uri' => (string) $response->effectiveUri(),
            'header' => $response->header('X-Case'),
        ]);
        break;

    case 'stream':
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "bytes\x00");
        rewind($stream);
        $response = $client->withBody($stream, 'application/octet-stream')->retry(2)->put('/stream');
        echo json_encode(['status' => $response->status()]);
        break;

    case 'download':
        $sink = fopen('php://temp', 'w+');
        $response = $client->sink($sink)->retry(2)->get('/download');
        echo json_encode([
            'status' => $response->status(),
            'sinkOpen' => is_resource($sink),
            'download' => is_resource($sink) ? stream_get_contents($sink) : null,
            'body' => $response->body(),
        ]);
        break;

    default:
        throw new InvalidArgumentException('Unknown transport scenario: '.$argv[2]);
}
