<?php

namespace Jiannei\LaravelHttp\Tests\Integration;

use RuntimeException;
use Symfony\Component\Process\Process;

// LARAVEL_HTTP_TEST_APP and LARAVEL_HTTP_NATIVE_APP are separate --no-dev projects.
// LARAVEL_HTTP_TEST_PHP selects the same child PHP for both, independently of Pest.
function runNativeHttpFixture(string ...$arguments): array
{
    $source = str_replace(
        ["\nuse Jiannei\\LaravelHttp\\Client\\", "\nuse Jiannei\\LaravelHttp\\Support\\Facades\\Http;"],
        ["\nuse Illuminate\\Http\\Client\\", "\nuse Illuminate\\Support\\Facades\\Http;"],
        file_get_contents(__DIR__.'/../fixtures/parity.php')
    );
    if (stripos($source, 'jiannei') !== false) {
        throw new RuntimeException('The native fixture must not reference the standalone package.');
    }

    // Pass the substituted source, not a path back into the package or a bootstrap from Pest.
    $process = new Process([
        getenv('LARAVEL_HTTP_TEST_PHP') ?: PHP_BINARY, '--', ...$arguments,
    ], getenv('LARAVEL_HTTP_NATIVE_APP'));
    $process->setInput($source)->setTimeout(15)->mustRun();

    return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
}

beforeAll(function () {
    foreach (['LARAVEL_HTTP_TEST_APP', 'LARAVEL_HTTP_NATIVE_APP'] as $name) {
        if (! getenv($name) || ! is_file(getenv($name).'/vendor/autoload.php')) {
            throw new RuntimeException('Set '.$name.' to an installed --no-dev consumer (see the parity CI job).');
        }
    }

    $nativePath = realpath(getenv('LARAVEL_HTTP_NATIVE_APP'));
    if ($nativePath === dirname(__DIR__, 2) || $nativePath === realpath(getenv('LARAVEL_HTTP_TEST_APP'))) {
        throw new RuntimeException('The native consumer must be separate from both Pest and the standalone app.');
    }

    $native = runNativeHttpFixture('environment');
    $standalone = runHttpFixture('parity', 'environment');
    expect($native['framework'])->toBe('13.50.0')
        ->and($native['packages'])->not->toContain('jiannei/laravel-http')
        ->and($native['factory'])->toBe('Illuminate\Http\Client\Factory')
        ->and($native['facade'])->toBe('Illuminate\Support\Facades\Http')
        ->and($standalone['framework'])->toBeNull()
        ->and($standalone['packages'])->toContain('jiannei/laravel-http')
        ->and($standalone['packages'])->not->toContain('illuminate/http')
        ->and($standalone['php'])->toBe($native['php'])
        ->and($standalone['http'])->toBe($native['http']);

    foreach ([$standalone, $native] as $consumer) {
        expect($consumer['packages'])->not->toContain('pestphp/pest')
            ->and($consumer['packages'])->not->toContain('phpunit/phpunit');
    }
    $majors = array_map(fn ($version) => explode('.', ltrim($version, 'v'))[0], $native['http']);
    expect([['7', '2', '2'], ['8', '3', '3']])->toContain($majors);
});

function compareHttpClients(string $case, string ...$arguments): array
{
    $native = runNativeHttpFixture($case, ...$arguments);
    $standalone = runHttpFixture('parity', $case, ...$arguments);

    expect($native['transportCalls'])->toBe($case === 'allow-list' ? 1 : 0)
        ->and($standalone)->toBe($native);

    return $standalone;
}

it('accepts the public method names, argument names and defaults of the pinned client', function () {
    $native = runNativeHttpFixture('signatures');
    $standalone = runHttpFixture('parity', 'signatures');
    expect($native['result'])->toHaveKey('PendingRequest::retry')
        ->and(array_intersect_key($standalone['result'], $native['result']))->toBe($native['result']);
});

it('runs the typed facade retry and 404 example from section 5', function () {
    $output = compareHttpClients('example');

    expect($output['result']['type'])->toBe('client:Response')
        ->and($output['result']['data']['user']['id'])->toBe(42)
        ->and($output['result']['error']['response']['status'])->toBe(404)
        ->and($output['result']['attempts'])->toBe(3)
        ->and($output['result']['empty'])->toBeTrue();
});

it('rebuilds the outgoing authorization header when retrying a 401', function () {
    $output = compareHttpClients('refresh-token');

    expect(array_column(array_column($output['records'], 'headers'), 'Authorization'))
        ->toBe([['Bearer expired'], ['Bearer renewed']])
        ->and($output['trace'])->toBe([['when', 'client:RequestException', 401, true, 'POST'], ['delay', 1, 401]])
        ->and($output['result']['status'])->toBe(200);
});

it('preserves the target host, path and encoding when expanding authenticated URL templates', function () {
    $templates = array_slice(compareHttpClients('url-parameters')['records'], 0, 4);
    expect(array_column($templates, 'url'))->toBe([
        'https://api.test/0', 'https://api.test/a%2Fb', 'https://api.test/%E4%B8%AD',
        'https://api.test/v1/a%2Fb%20c?tags=a&tags=b',
    ])->and(array_column(array_column($templates, 'headers'), 'Authorization'))->toBe(array_fill(0, 4, ['Bearer test-token']));
});

it('compares the actual JSON list sent by the verb, not just request metadata', function () {
    $output = compareHttpClients('lists');

    expect($output['records'][0]['body'])->toBe('{"ids":[3,2]}');
});

it('only attaches files to payloads and reindexes top-level numeric keys', function () {
    $output = compareHttpClients('verb-payloads');
    expect(array_column($output['records'], 'body'))->toBe([
        '', '', '', '["a","b"]', '0=a&1=b', '{"nested":{"1":"a","2":"b"}}',
    ]);
});

it('reads raw, empty and scalar inputs from the outgoing request', function () {
    $output = compareHttpClients('outgoing-data');
    expect($output['result'])->toBe([['id' => 42], ['id' => 42], ['id' => '42'], 42, false, 'hello']);
});

it('filters falsey callback results without changing direct URL shorthand', function () {
    expect(compareHttpClients('falsey-fakes')['result'])->toBe([201, 202, 204, true]);
});

it('applies the facade guard and fakes to the next injection after rebinding', function () {
    $output = compareHttpClients('rebound-factory');
    expect($output['result'])->toMatchArray(['shared' => true, 'guard' => true, 'hit' => 201])
        ->and($output['result']['miss']['type'])->toBe('client:StrayRequestException')
        ->and($output['records'])->toHaveCount(1);
});

it('delivers the HTTP exception after a single known-size short read', function () {
    $expected = [
        'result' => [true, "HTTP request returned status code 503:\nab (truncated...)\n", 1],
        'trace' => [4], 'records' => [], 'transportCalls' => 0,
    ];
    expect(runHttpFixture('parity', 'exception-short-read'))->toBe($expected);

    // PSR-7 2.x rewinds to zero; 3.x and the standalone client restore the original cursor.
    $psr7 = runNativeHttpFixture('environment')['http'][2];
    if (strpos(ltrim($psr7, 'v'), '2.') === 0) {
        $expected['result'][2] = 0;
    }
    expect(runNativeHttpFixture('exception-short-read'))->toBe($expected);
});

it('records every synchronous connection failure with a null response', function (string $case, int $attempts) {
    $output = compareHttpClients($case);

    expect($output['result']['type'])->toBe('client:ConnectionException')
        ->and($output['result']['withoutResponse'])->toBe($attempts)
        ->and(array_column($output['records'], 'response'))->toBe(array_fill(0, $attempts, null));
})->with([['failed-connection', 1], ['connection-no-throw', 2]]);

it('dispatches events in order around HTTP errors, connection failures and recovery', function () {
    $output = compareHttpClients('events');

    expect(array_column($output['trace'], 0))->toBe([
        'client:Events\RequestSending', 'before', 'client:Events\ResponseReceived', 'after', 'when',
        'client:Events\RequestSending', 'before', 'client:Events\ConnectionFailed', 'when',
        'client:Events\RequestSending', 'before', 'client:Events\ResponseReceived', 'after',
    ]);
});

it('matches the pinned client for each isolated scenario', function (string $case) {
    compareHttpClients($case);
})->with([
    'retry-refused', 'retry-callback-throws', 'retry-no-throw', 'failed-request',
    'json', 'throw', 'throw-conditions', 'exception-summary', 'status-helpers',
    'timeouts', 'base-url', 'headers', 'request-data',
    'fake-values', 'repeat-fake', 'overlap', 'empty-sequence',
    'guard', 'allow-list', 'redirect', 'global-options', 'middleware',
    'async', 'async-chain', 'request-conditions', 'pool', 'pool-limited', 'batch-mixed', 'batch-rejected',
]);

// Section 4: the number of predicate calls is not the number of attempts.
$statuses = ['204', '301', '302', '304', '401', '403', '429', '500', '503', 'connection'];

it('matches synchronous retries, including a null retry reason on redirects', function (string $status) {
    $output = compareHttpClients('retry', $status);
    $connection = $status === 'connection';
    $failed = (int) $status >= 400;
    $reason = $connection ? 'client:ConnectionException' : ($failed ? 'client:RequestException' : null);
    $calls = $status === '204' ? 0 : ($failed ? 2 : 1);

    expect($output['records'])->toHaveCount($connection || $failed ? 2 : 1)
        ->and($output['trace'])->toBe(array_fill(0, $calls, [$reason, true, 'GET']))
        ->and($output['result']['type'])->toBe($reason ?? 'client:Response')
        ->and($output['result']['state'])->toBe($connection ? null : [$status === '204', $failed]);
})->with($statuses);

it('matches asynchronous retry decisions, delays and final values', function (string $status) {
    $output = compareHttpClients('async-retry', $status);
    expect(array_column($output['trace'], 0))->toBe($status === '204' ? ['send'] : ['send', 'when', 'send', 'when']);
})->with($statuses);

it('matches single-item batch callbacks and accounting without retry or throw', function (string $status) {
    $output = compareHttpClients('batch', $status);
    $failed = $status === 'connection' || (int) $status >= 400;
    $callbacks = $status === '204' ? ['progress', 'then'] : ($failed ? ['catch'] : ['then']);

    expect(array_column($output['trace'], 0))->toBe(['before', ...$callbacks, 'finally'])
        ->and($output['result']['state'])->toBe([
            'total' => 1, 'pending' => 0, 'failed' => $failed ? 1 : 0, 'processed' => 1,
            'finished' => true, 'hasFailures' => $failed,
        ]);
})->with($statuses);

function expectedParityResponse(int $status, string $body = '', array $headers = []): array
{
    return ['type' => 'client:Response', 'status' => $status, 'body' => $body, 'headers' => $headers];
}

function expectedParityError(string $type, string $message, int $code = 0, ?array $response = null): array
{
    return ['type' => $type, 'code' => $code, 'message' => $message, 'response' => $response];
}

it('rejects a throwing async condition and recovers only the separate otherwise chain', function (string $case) {
    $output = compareHttpClients($case);
    $error = expectedParityError('DomainException', 'condition');

    expect($output['result'])->toBe([
        'original' => ['before' => 'pending', 'threw' => $error, 'after' => 'rejected'],
        'handled' => ['before' => 'pending', 'returned' => $error, 'after' => 'fulfilled'],
    ])->and($output['trace'])->toBe([
        ['original', 'condition', 422], ['handled', 'condition', 422], ['otherwise', $error],
    ])->and(array_column($output['records'], 'response'))->toBe(array_fill(0, 2, expectedParityResponse(422, 'abcdefgh')));
})->with(['async-throw-if', 'async-throw-unless']);

it('fulfills both chains with the exception from throw or the retry predicate', function (string $case) {
    $output = compareHttpClients($case);
    $response = expectedParityResponse(422, 'abcdefgh');
    $when = $case === 'async-when-throws';
    $error = $when ? expectedParityError('DomainException', 'when')
        : expectedParityError('client:RequestException', "HTTP request returned status code 422:\nabcdefgh\n", 422, $response);
    $chain = ['before' => 'pending', 'returned' => $error, 'after' => 'fulfilled'];

    expect($output['result'])->toBe(['original' => $chain, 'handled' => $chain])
        ->and($output['trace'])->toBe($when ? [['original', 'when', 422], ['handled', 'when', 422]] : [])
        ->and(array_column($output['records'], 'response'))->toBe([$response, $response]);
})->with(['async-throw', 'async-when-throws']);

$invalidHeaderError = expectedParityError('InvalidArgumentException',
    'HTTP header values must be scalar, null, Laravel Stringable, or arrays of scalar, null, or Laravel Stringable values.');

it('throws from buildPromise without constructing a rejected promise', function () use ($invalidHeaderError) {
    $output = compareHttpClients('async-build-failure');

    expect($output['result'])->toBe([
        'before' => 'pending', 'threw' => $invalidHeaderError, 'after' => 'pending', 'needsBuild' => true, 'same' => true,
    ])->and($output['trace'])->toBe([])->and($output['records'])->toBe([]);
});

it('stops scheduling at a build failure even when a slot opens after progress', function (string $case, string $mode) use ($invalidHeaderError) {
    $output = compareHttpClients($case, $mode);
    $later = $mode === 'invalid-later';
    $first = 'https://api.test/users/first';
    $result = ['threw' => $invalidHeaderError];
    $trace = $later ? [['fake', $first]] : [];
    if ($case === 'batch-dispatch') {
        $result['state'] = [
            'total' => $later ? 3 : 2, 'pending' => 2, 'failed' => 0, 'processed' => $later ? 1 : 0,
            'finished' => false, 'hasFailures' => false,
        ];
        $trace = $later ? [['before'], ['fake', $first], ['progress', 'first', 201]] : [['before']];
    }

    expect($output['result'])->toBe($result)->and($output['trace'])->toBe($trace)
        ->and(array_column($output['records'], 'url'))->toBe($later ? [$first] : [])
        ->and(array_column($output['records'], 'response'))->toBe($later ? [expectedParityResponse(201, 'ok')] : []);
})->with([
    ['pool-dispatch', 'invalid-first'], ['pool-dispatch', 'invalid-later'],
    ['batch-dispatch', 'invalid-first'], ['batch-dispatch', 'invalid-later'],
]);

it('keeps a user then rejection under its pool key and starts the next request', function () {
    $output = compareHttpClients('pool-dispatch', 'then');
    $ok = expectedParityResponse(201, 'ok');

    expect($output['result'])->toBe(['items' => ['bad' => expectedParityError('InvalidArgumentException', 'then'), 'last' => $ok]])
        ->and($output['trace'])->toBe([
            ['fake', 'https://api.test/users/bad'], ['rejected'], ['fake', 'https://api.test/users/last'],
        ])->and(array_column($output['records'], 'response'))->toBe([$ok, $ok]);
});

it('distinguishes a rejected user callback from a connection failure in a batch', function (string $mode) {
    $output = compareHttpClients('batch-dispatch', $mode);
    $connection = $mode === 'connection';
    $error = expectedParityError('client:ConnectionException', 'offline');
    $ok = expectedParityResponse(201, 'ok');
    $items = $connection ? ['bad' => $error, 'last' => $ok] : ['last' => $ok];
    $trace = [
        ['before'], ['fake', 'https://api.test/users/bad'], $connection ? ['catch', 'bad', $error] : ['rejected'],
        ['fake', 'https://api.test/users/last'], ['progress', 'last', 201],
    ];
    if (! $connection) {
        $trace[] = ['then', ['last']];
    }
    $trace[] = ['finally', array_keys($items)];

    expect($output['result'])->toBe(['items' => $items, 'state' => [
        'total' => 2, 'pending' => 0, 'failed' => $connection ? 1 : 0, 'processed' => 2,
        'finished' => true, 'hasFailures' => $connection,
    ]])->and($output['trace'])->toBe($trace)
        ->and(array_column($output['records'], 'response'))->toBe($connection ? [$ok] : [$ok, $ok]);
})->with(['then', 'connection']);

it('stops overlapping fakes at the first connection failure even after a 201 match', function (string $mode) {
    $output = compareHttpClients('overlap-order', $mode);
    $url = 'https://api.test/users';
    $error = expectedParityError('client:ConnectionException', 'offline');

    expect($output['result'])->toBe([
        'threw' => $error,
        'empty' => ['before' => true, 'middle' => $mode === 'failedConnection' ? null : true, 'after' => false],
    ])->and($output['trace'])->toBe([
        ['client:Events\RequestSending', $url, []], ['client:Events\ConnectionFailed', $url, $error],
    ])->and(array_column($output['records'], 'url'))->toBe([$url])
        ->and(array_column($output['records'], 'response'))->toBe([null]);
})->with(['failedConnection', 'pushFailedConnection']);

it('consumes every successful overlapping sequence but returns only the first match', function () {
    $output = compareHttpClients('overlap-order', 'success');
    $url = 'https://api.test/users';
    $created = expectedParityResponse(201);

    expect($output['result'])->toBe([
        'returned' => $created, 'empty' => ['before' => true, 'middle' => true, 'after' => true],
    ])->and($output['trace'])->toBe([
        ['client:Events\RequestSending', $url, []], ['client:Events\ResponseReceived', $url, 201],
    ])->and(array_column($output['records'], 'response'))->toBe([$created]);
});

it('keeps pending fakes concurrent even though the pinned factory waits for stats', function () {
    $native = runNativeHttpFixture('pool-pending-fake');
    $standalone = runHttpFixture('parity', 'pool-pending-fake');
    $items = [
        'one' => expectedParityResponse(200, 'one'), 'two' => expectedParityResponse(200, 'two'),
        'three' => expectedParityResponse(200, 'three'),
    ];

    expect($native['transportCalls'])->toBe(0)->and($standalone['transportCalls'])->toBe(0)
        ->and($native['result'])->toBe(['peak' => 1, 'pending' => [], 'items' => $items])
        ->and($standalone['result'])->toBe(['peak' => 2, 'pending' => [], 'items' => $items])
        ->and($native['trace'])->toBe([
            ['start', 'one'], ['resolve', 'one'], ['start', 'two'], ['resolve', 'two'], ['start', 'three'], ['resolve', 'three'],
        ])->and($standalone['trace'])->toBe([
            ['start', 'one'], ['start', 'two'], ['resolve', 'one'], ['resolve', 'two'], ['start', 'three'], ['resolve', 'three'],
        ])->and($standalone['records'])->toBe($native['records'])
        ->and(array_column($native['records'], 'response'))->toBe(array_values($items));
});

it('refreshes the async exception after when for delay and completion, preserving null reasons', function (string $mode) {
    $output = compareHttpClients('async-retry-summary', $mode);
    $cached = $mode === '304';
    $response = expectedParityResponse($cached ? 304 : 422, 'abcdefgh');
    $reason = $cached ? null : expectedParityError('client:RequestException', "HTTP request returned status code 422:\nabcdefgh\n", 422, $response);
    $snapshot = $cached ? null : [
        'error' => expectedParityError('client:RequestException', "HTTP request returned status code 422:\nabcd (truncated...)\n", 422, $response),
        'sameException' => false, 'sameResponse' => true,
    ];
    $when = ['when', $reason, true, 'GET'];

    expect($output['result'])->toBe(['value' => $snapshot, 'state' => 'fulfilled'])
        ->and($output['trace'])->toBe($mode === 'refuse' ? [$when] : [$when, ['delay', 1, $snapshot], $when])
        ->and(array_column($output['records'], 'response'))->toBe($mode === 'refuse' ? [$response] : [$response, $response]);
})->with(['refuse', 'retry', '304']);

it('distinguishes the default 503 path from synchronous and asynchronous http_errors', function (string $mode) {
    $output = compareHttpClients('http-errors', '503', $mode);
    $url = 'https://api.test/users';
    $response = expectedParityResponse(503, 'offline');
    $trace = [['client:Events\RequestSending', $url, []], ['before', $url, $mode !== 'default']];
    if ($mode === 'default') {
        $result = ['returned' => $response];
        $trace[] = ['client:Events\ResponseReceived', $url, 503];
        $trace[] = ['after', 503];
    } elseif ($mode === 'async') {
        $result = ['returned' => $response, 'state' => 'fulfilled'];
    } else {
        $result = [
            'threw' => expectedParityError('client:RequestException', "HTTP request returned status code 503:\noffline\n", 503, $response),
            'previous' => null,
        ];
    }

    expect($output['result'])->toBe($result)->and($output['trace'])->toBe($trace)
        ->and(array_column($output['records'], 'url'))->toBe($mode === 'sync' ? [$url, $url] : [$url])
        ->and(array_column($output['records'], 'response'))->toBe($mode === 'sync' ? [$response, $response] : [$response]);
})->with(['default', 'sync', 'async']);

it('records the redirect limit response twice only on synchronous sends', function (string $mode) {
    $output = compareHttpClients('http-errors', 'redirect', $mode);
    $url = 'https://api.test/users';
    $enabled = $mode !== 'default';
    $async = $mode === 'async';
    $first = expectedParityResponse(302, 'first', ['Location' => ['/users/end']]);
    $second = expectedParityResponse(302, 'second', ['Location' => ['/users/last']]);
    $message = 'Will not follow more than 1 redirects';

    expect($output['result'])->toBe($async ? ['returned' => $second, 'state' => 'fulfilled'] : [
        'threw' => expectedParityError('client:ConnectionException', $message),
        'previous' => expectedParityError('GuzzleHttp\Exception\TooManyRedirectsException', $message, 302),
    ])->and($output['trace'])->toBe([
        ['client:Events\RequestSending', $url, []], ['before', $url, $enabled],
        ['client:Events\RequestSending', $url.'/end', []], ['before', $url.'/end', $enabled],
    ])->and(array_column($output['records'], 'url'))->toBe($async ? [$url, $url.'/end'] : [$url, $url.'/end', $url.'/end'])
        ->and(array_column($output['records'], 'response'))->toBe($async ? [$first, $second] : [$first, $second, $second]);
})->with(['default', 'sync', 'async']);

it('isolates tokens per async send instead of using the last token for both hosts', function () {
    $native = runNativeHttpFixture('async-credentials');
    $standalone = runHttpFixture('parity', 'async-credentials');
    foreach ([$native, $standalone] as $output) {
        expect($output['transportCalls'])->toBe(0)
            ->and(array_column($output['records'], 'url'))->toBe(['https://a.test/one', 'https://b.test/two'])
            ->and(array_column($output['result'], 'status'))->toBe([200, 200]);
    }
    expect(array_column(array_column($native['records'], 'headers'), 'Authorization'))
        ->toBe([['Bearer second'], ['Bearer second']])
        ->and(array_column(array_column($standalone['records'], 'headers'), 'Authorization'))
        ->toBe([['Bearer first'], ['Bearer second']]);
});

it('keeps the grade C empty-array URL fake distinct from an unfaked native request', function () {
    $native = runNativeHttpFixture('empty-url-array');
    $standalone = runHttpFixture('parity', 'empty-url-array');

    expect($native['transportCalls'])->toBe(0)
        ->and($native['result']['type'])->toBe('client:StrayRequestException')
        ->and($native['records'])->toBe([])
        ->and($standalone['transportCalls'])->toBe(0)
        ->and($standalone['result']['type'])->toBe('client:Response')
        ->and($standalone['result']['status'])->toBe(200)
        ->and($standalone['result']['body'])->toBe('[]')
        ->and($standalone['result']['headers']['Content-Type'])->toBe(['application/json'])
        ->and($standalone['records'])->toHaveCount(1);
});
