<?php

use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\CurlVersion;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Jiannei\LaravelHttp\Client\Batch;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\Pool;
use Jiannei\LaravelHttp\Client\Response;

require getcwd().'/vendor/autoload.php';

$factory = (new Factory)->globalOptions(['proxy' => '', 'timeout' => 4, 'allow_redirects' => false]);
$factory->preventStrayRequests()->allowStrayRequests([$argv[1].'/*']);
$client = $factory->baseUrl($argv[1]);

// The consumer and the Pest runner can have different extensions enabled.
$curlMulti = function_exists('curl_init') && function_exists('curl_multi_init') && function_exists('curl_multi_exec');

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

    case 'timeout':
        $factory->record();
        try {
            $client->timeout(0.1)->get('/timeout');
            throw new RuntimeException('Expected to time out before receiving response headers.');
        } catch (ConnectionException $e) {
            echo json_encode([
                'error' => get_class($e),
                'recorded' => $factory->recorded()->map(function ($pair) {
                    return [$pair[0]->url(), $pair[1]];
                })->all(),
            ]);
        }
        break;

    case 'pool':
        $results = $factory->pool(function (Pool $pool) use ($argv) {
            $pool->as('file')->retry([1])->get($argv[1].'/download');
            $pool->get($argv[1].'/missing');
        }, 2);
        echo json_encode(['file' => $results['file']->body(), 'missing' => $results[0]->status()]);
        break;

    case 'concurrent':
        // Use the pool's own shared handler. Newer Guzzle may decline an unsupported libcurl.
        if (! $curlMulti || (is_callable([CurlVersion::class, 'supportsCurlHandler']) && ! CurlVersion::supportsCurlHandler())) {
            echo json_encode(['skip' => 'Real pool concurrency requires a supported cURL multi handler.']);
            break;
        }
        $urls = [$argv[1].'/concurrent', $argv[4].'/concurrent', $argv[5].'/concurrent'];
        $factory->allowStrayRequests($urls);
        $results = $factory->pool(function (Pool $pool) use ($urls) {
            foreach ($urls as $url) {
                $pool->get($url);
            }
        }, (int) $argv[3]);
        ksort($results);
        echo json_encode(array_map(function (Response $response) {
            return [$response->status(), $response->body()];
        }, $results));
        break;

    case 'stream':
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "bytes\x00");
        rewind($stream);
        $response = $client->withBody($stream, 'application/octet-stream')->retry(2)->put('/stream');
        echo json_encode(['status' => $response->status()]);
        break;

    case 'multipart':
    case 'offset':
        $stream = Utils::streamFor('skip:payload');
        $stream->seek(5);
        $async = $argv[3] === 'async';
        $client->async($async)->retry(2);
        if ($argv[2] === 'multipart') {
            $pipe = Utils::streamFor('ignore:second');
            $pipe->seek(7);
            $response = $client->attach('first', $stream, 'first.txt')
                ->attach('pipe', new NoSeekStream($pipe), 'pipe.txt')
                ->attach('empty', Utils::streamFor(''), 'empty.txt')
                ->post('/multipart', ['field' => 'form']);
        } else {
            $body = $argv[4] === 'no-seek' ? new NoSeekStream($stream) : $stream;
            $response = $client->withBody($body, 'application/octet-stream')->put('/offset');
        }
        if ($async) {
            $response = $response->wait();
            if ($response instanceof Throwable) {
                throw $response;
            }
        }
        echo json_encode(['status' => $response->status()]);
        break;

    case 'truncated':
    case 'truncated-always':
        // Guzzle 6/7 StreamHandler can return a successful response at early EOF.
        $mode = $argv[3];
        $curl = function_exists('curl_init') && function_exists('curl_exec');
        $stream = ($argv[4] ?? '') === 'stream';
        if ($stream && ! class_exists(ResponseTransferException::class)) {
            echo json_encode(['skip' => 'Early EOF detection with StreamHandler requires Guzzle 8.']);
            break;
        }
        if (! $stream && ! $curlMulti && ! $curl) {
            echo json_encode(['skip' => 'Detecting a partial response requires a cURL handler.']);
            break;
        }
        $handler = $stream ? new StreamHandler : ($curl && ($mode === 'sync' || ! $curlMulti) ? new CurlHandler : new CurlMultiHandler);
        $url = $argv[1].'/'.$argv[2];
        $target = tmpfile();
        $path = stream_get_meta_data($target)['uri'];
        file_put_contents($path, 'original');
        $transfers = $when = $received = [];
        $download = function ($pending) use ($handler, $stream, $path, $url, &$transfers, &$when, &$received) {
            return $pending->setHandler($handler)->sink($path)->withOptions([
                'stream' => $stream,
                'on_stats' => function (TransferStats $stats) use (&$transfers) {
                    $info = $stats->getHandlerStats();
                    if (isset($info['http_code'])) {
                        $transfers[] = [$info['http_code'], (int) $info['size_download'], $stats->getHandlerErrorData()];
                    }
                },
            ])->afterResponse(function (Response $response) use (&$received) {
                $received[] = $response->status();
            })->retry(2, 0, function ($error) use ($path, &$when) {
                $when[] = [get_class($error), $error->getPrevious() instanceof TransferException, file_get_contents($path)];

                return true;
            }, false)->get($url);
        };

        $thrown = false;
        $batchStats = null;
        if ($mode === 'batch') {
            $callbacks = [];
            $batch = $factory->batch(function (Batch $batch) use ($download) {
                $download($batch->as('file'));
            })->progress(function () use (&$callbacks) {
                $callbacks[] = 'progress';
            })->catch(function ($batch, $key, $error) use (&$callbacks) {
                $callbacks[] = ['catch', $key, get_class($error)];
            })->then(function () use (&$callbacks) {
                $callbacks[] = 'then';
            });
            $result = $batch->send()['file'];
            $batchStats = [
                'total' => $batch->totalRequests,
                'pending' => $batch->pendingRequests,
                'failed' => $batch->failedRequests,
                'callbacks' => $callbacks,
            ];
        } elseif ($mode === 'async') {
            $result = $download($client->async())->wait();
        } else {
            try {
                $result = $download($client);
            } catch (ConnectionException $e) {
                $thrown = true;
                $result = $e;
            }
        }
        echo json_encode([
            'result' => $result instanceof Response
                ? [get_class($result), $result->status(), $result->body()]
                : [get_class($result), $result->getPrevious() instanceof TransferException],
            'thrown' => $thrown,
            'sink' => file_get_contents($path),
            'transfers' => $transfers,
            'received' => $received,
            'when' => $when,
            'batch' => $batchStats,
        ]);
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
