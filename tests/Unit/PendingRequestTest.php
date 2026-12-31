<?php

namespace Jiannei\LaravelHttp\Tests\Unit;


use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\PendingRequest;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\RequestException;
use Jiannei\LaravelHttp\Client\Response;
use LogicException;

it('overrides scalar options, merges header lists by index and removes stale credentials', function () {
    $options = (new PendingRequest)->timeout(2)->withToken('old')
        ->withHeaders(['X-List' => ['one', 'two'], 'X-Keep' => 'yes'])
        ->withOptions(['timeout' => 5, 'verify' => false, 'http_errors' => false])
        ->withDigestAuth('alice', 'pass')
        ->mergeOptions([
            'headers' => ['authorization' => 'Bearer new', 'X-List' => ['three']],
            'auth' => ['new', 'secret'],
            'verify' => true,
        ]);

    expect($options['timeout'])->toBe(5)
        ->and($options['verify'])->toBeTrue()
        ->and($options['http_errors'])->toBeFalse()
        ->and($options['auth'])->toBe(['new', 'secret'])
        ->and($options['headers'])->toHaveCount(3)
        ->and($options['headers']['authorization'])->toBe('Bearer new')
        ->and($options['headers']['X-List'])->toBe(['three', 'two'])
        ->and($options['headers']['X-Keep'])->toBe('yes');
});

it('sends only the last authentication method', function (PendingRequest $client, string $expected) {
    $client->get('https://api.test');

    $request = $this->factory->recorded()->first()[0];
    expect($request->header('Authorization'))->toBe([$expected]);
})->with([
    'basic to bearer' => [
        fn () => $this->factory->fake()->withBasicAuth('old', 'secret')->withToken('new'),
        'Bearer new',
    ],
    'digest to bearer' => [
        fn () => $this->factory->fake()->withDigestAuth('old', 'secret')->withToken('new'),
        'Bearer new',
    ],
    'bearer to basic' => [
        fn () => $this->factory->fake()->withToken('old')->withBasicAuth('user', 'pass'),
        'Basic '.base64_encode('user:pass'),
    ],
]);

it('clears stale credentials when switching between digest and bearer authentication', function () {
    $client = (new PendingRequest)->withToken('old')->withDigestAuth('user', 'pass');
    $options = $client->mergeOptions();

    expect($options['headers'] ?? [])->not->toHaveKey('Authorization')
        ->and($options['auth'])->toBe(['user', 'pass', 'digest'])
        ->and($client->withToken('new')->mergeOptions())->not->toHaveKey('auth');
});

it('treats header names case-insensitively within a single call', function () {
    $this->factory->fake()->withHeaders([
        'Authorization' => 'old', 'authorization' => 'new',
        'x-list' => 'old', 'X-List' => ['one', 'two'],
    ])->get('https://api.test');

    $request = $this->factory->recorded()->first()[0];
    expect($request->header('Authorization'))->toBe(['new'])
        ->and($request->header('X-List'))->toBe(['one', 'two']);
});

it('merges nested maps and replaces list entries by index, retaining unspecified entries', function () {
    $defaults = ['meta' => ['tenant' => 42, 'region' => 'us', 'ids' => [1, 2], 'tags' => ['old']]];
    $data = ['meta' => ['region' => 'eu', 'ids' => [3], 'tags' => []]];
    $expected = ['meta' => ['tenant' => 42, 'region' => 'eu', 'ids' => [3, 2], 'tags' => ['old']]];

    $this->factory->fake();
    $this->factory->withOptions(['json' => $defaults])->post('https://api.test/json', $data);
    $this->factory->withOptions(['form_params' => $defaults])->asForm()->post('https://api.test/form', $data);
    $this->factory->withOptions(['query' => $defaults])->get('https://api.test/query', $data);
    $this->factory->withOptions(['json' => $defaults])->post('https://api.test/defaults');

    [[$json], [$form], [$query], [$unchanged]] = $this->factory->recorded()->all();
    expect(json_decode($json->body(), true))->toBe($expected)
        ->and($form->body())->toBe(http_build_query($expected))
        ->and($query->url())->toBe('https://api.test/query?'.http_build_query($expected))
        ->and($unchanged->data())->toBe($defaults);
});

it('runs beforeSending once per attempt including the initial request', function () {
    $this->factory->fakeSequence()->pushStatus(429)->pushStatus(503)->push(['ok' => true]);
    $calls = [];
    $response = $this->factory->beforeSending(function (Request $request) use (&$calls) {
        $calls[] = $request->data();
    })->retry(3)->get('https://api.test/users?user%5Bid%5D=5#not-query');

    expect($calls)->toBe(array_fill(0, 3, ['user' => ['id' => '5']]))
        ->and($response['ok'])->toBeTrue();
    $this->factory->assertSentCount(3);
    $this->factory->assertSequencesAreEmpty();
});

it('returns HTTP errors until explicitly asked to throw', function () {
    $this->factory->fakeSequence()->pushStatus(404);
    $missing = $this->factory->get('https://api.test/missing');

    expect($missing->clientError())->toBeTrue()
        ->and($missing->serverError())->toBeFalse()
        ->and($missing->failed())->toBeTrue()
        ->and(fn () => $missing->throw())->toThrow(RequestException::class);
});

it('throws the last failed response after exhausting retries', function () {
    $this->factory->fakeSequence()->pushStatus(500)->push('unavailable', 503);

    expect(fn () => $this->factory->retry(2)->get('https://api.test/down'))
        ->toThrow(function (RequestException $exception) {
            expect($exception->getCode())->toBe(503)
                ->and($exception->response->body())->toBe('unavailable');
        });
    $this->factory->assertSentCount(2);
});

it('preserves the last transport exception after retrying a connection failure', function () {
    $request = new PsrRequest('GET', 'https://api.test/');
    $error = new ConnectException('unreachable', $request);
    $handler = new MockHandler([new ConnectException('timeout', $request), $error]);
    $client = (new PendingRequest)->withOptions(['handler' => $handler])->retry(2);

    expect(fn () => $client->get('https://api.test/'))
        ->toThrow(fn (ConnectionException $exception) => expect($exception->getPrevious())->toBe($error));
    expect($handler)->toHaveCount(0);
});

it('treats timeouts before receiving response headers as connection failures', function () {
    $error = new NetworkTimeoutException('timeout', new PsrRequest('GET', 'https://api.test/'));
    $options = ['handler' => new MockHandler([$error])];

    expect(fn () => (new PendingRequest)->send('GET', 'https://api.test/', $options))
        ->toThrow(fn (ConnectionException $exception) => expect($exception->getPrevious())->toBe($error));
})->skip(! class_exists(NetworkTimeoutException::class), 'Guzzle 8 distinguishes network and connection timeouts.');

it('returns the first matching fake but consumes overlapping sequences', function () {
    $fallback = $this->factory->sequence()->pushStatus(418);
    $this->factory->preventStrayRequests()->fake(['api.test/users' => Factory::response('specific'), '*' => $fallback]);

    expect($this->factory->get('https://api.test/users')->body())->toBe('specific');
    $this->factory->assertSequencesAreEmpty();
});

it('never sends an explicit empty-array URL fake to the supplied transport', function () {
    $handler = new MockHandler([new PsrResponse(500)]);
    $response = $this->factory->fake(['api.test/users' => []])->withOptions(['handler' => $handler])
        ->get('https://api.test/users');

    expect($response->json())->toBe([])->and($handler)->toHaveCount(1);
});

it('records unmatched fakes sent through the configured transport and middleware', function () {
    $this->factory->allowStrayRequests(['https://api.test/v1/users'])
        ->fake(['other.test/*' => Factory::response('stub')]);
    $handler = new MockHandler([new PsrResponse(202, ['X-Trace' => 'a'], 'transport')]);
    $stats = null;
    $response = $this->factory->baseUrl('https://api.test/v1/')->withOptions([
        'handler' => $handler,
        'on_stats' => function ($value) use (&$stats) {
            $stats = $value;
        },
    ])->withMiddleware(fn ($next) => fn ($request, $options) => $next(
        $request->withHeader('X-Transport', 'yes'), $options
    ))->patch('/users', ['active' => false]);

    expect($response->body())->toBe('transport')
        ->and($response->header('x-trace'))->toBe('a')
        ->and($response->transferStats)->toBe($stats)
        ->and((string) $response->effectiveUri())->toBe('https://api.test/v1/users')
        ->and($handler)->toHaveCount(0)
        ->and($handler->getLastRequest()->getHeaderLine('X-Transport'))->toBe('yes')
        ->and((string) $handler->getLastRequest()->getBody())->toBe('{"active":false}');
    $this->factory->assertSent(fn (Request $request, Response $response) => $request->method() === 'PATCH'
        && $response->status() === 202);
});

it('fakes and records redirects without modifying the supplied handler stack', function () {
    $handler = new MockHandler([
        new PsrResponse(302, ['Location' => '/next?page=2']),
        new PsrResponse(200, [], 'transport'),
    ]);
    $stack = HandlerStack::create($handler);
    $this->factory->allowStrayRequests(['https://api.test/start?page=1'])
        ->fake(['api.test/next*' => Factory::response('fake')]);
    $seen = [];
    $response = $this->factory->withOptions(['handler' => $stack])
        ->beforeSending(function (Request $request) use (&$seen) {
            $seen[] = $request->data();
        })->get('https://api.test/start', ['page' => 1]);

    expect($response->body())->toBe('fake')
        ->and($seen)->toBe([['page' => 1], ['page' => '2']])
        ->and($this->factory->recorded()->last()[0]->data())->toBe(['page' => '2'])
        ->and($handler)->toHaveCount(1);
    $this->factory->assertSentCount(2);

    $other = (new PendingRequest)->withOptions(['handler' => $stack])->get('https://api.test/next');
    expect($other->body())->toBe('transport')->and($handler)->toHaveCount(0);
    $this->factory->assertSentCount(2);
});

it('preserves POST data across a 307 and switches to query data after a 302', function () {
    $this->factory->fakeSequence('api.test/s*')->push('', 307, ['Location' => '/same'])
        ->push('', 302, ['Location' => '/list?sort=asc']);
    $this->factory->stubUrl('api.test/list*', fn (Request $request, array $options) => Factory::response([
        $request->data(), $options['laravel_data'],
    ]));

    $response = $this->factory->post('https://api.test/start', ['item' => 42]);
    [, [$preserved], [$redirected]] = $this->factory->recorded()->all();
    expect($preserved->method())->toBe('POST')
        ->and($preserved->data())->toBe(['item' => 42])
        ->and($redirected->method())->toBe('GET')
        ->and($redirected->data())->toBe(['sort' => 'asc'])
        ->and($response->json())->toBe([['sort' => 'asc'], ['sort' => 'asc']]);
});

it('does not replace a preserved GET body with the redirect query', function () {
    $this->factory->fakeSequence()->push('', 307, ['Location' => '/next?other=1'])->pushStatus(200);
    $this->factory->send('GET', 'https://api.test/start', ['json' => ['id' => 42]]);

    $request = $this->factory->recorded()->last()[0];
    expect($request->body())->toBe('{"id":42}')
        ->and($request->data())->toBe(['id' => 42]);
});

it('writes only the final download to the sink on retry', function ($sink) {
    $this->factory->fakeSequence()->push('long failure message', 503)->push('ok');
    $stream = Utils::streamFor($sink);

    try {
        $response = $this->factory->sink($sink)->retry(2)->get('https://api.test/download');

        expect($response->body())->toBe('ok')
            ->and($stream->getContents())->toBe('ok');
        $this->factory->assertSentCount(2);
    } finally {
        $stream->close();
    }
})->with([
    'PHP resource' => [fn () => fopen('php://temp', 'w+')],
    'PSR-7 stream' => [fn () => Utils::streamFor('')],
]);

it('writes the last error body to the sink even when retries are exhausted', function () {
    $this->factory->fakeSequence()->push('first failure', 503)->push('last', 500);
    $sink = fopen('php://temp', 'w+');

    try {
        expect(fn () => $this->factory->retry(2)->sink($sink)->get('https://api.test/download'))
            ->toThrow(fn (RequestException $exception) => expect($exception->response->body())->toBe('last'));
        expect(stream_get_contents($sink))->toBe('last');
    } finally {
        fclose($sink);
    }
});

it('does not read streams for assertions or reuse them on the next request', function () {
    $stream = uploadStream("\x00hello");
    $client = $this->factory->fake()->withBody($stream, 'application/octet-stream');
    $client->put('https://api.test/one');
    $client->put('https://api.test/two');

    [[$first], [$second]] = $this->factory->recorded()->all();
    expect($first->data())->toBe([])
        ->and(ftell($stream))->toBe(0)
        ->and($first->body())->toBe("\x00hello")
        ->and($second->body())->toBe('');
});

it('replays a seekable body after the transport consumes it', function () {
    $client = (new PendingRequest)->withBody(uploadStream('bytes'), 'application/octet-stream');

    expect(uploadAttempts($client))->toBe(['bytes', 'bytes']);
});

it('replays multipart streams on retry', function () {
    $client = (new PendingRequest)->attach('doc', uploadStream('document contents'), 'data.txt');

    expect(uploadAttempts($client))->toHaveCount(2)->each->toContain('document contents');
});

it('preserves empty files and the string zero without reusing attachments', function () {
    $client = $this->factory->fake()->asJson()->attach('doc', '', 'empty.txt')->attach('digit', '0', 'zero.txt');
    $client->post('https://api.test/upload');
    $client->post('https://api.test/next', ['field' => 'text']);

    [[$upload], [$next]] = $this->factory->recorded()->all();
    expect($upload->hasFile('doc', '', 'empty.txt'))->toBeTrue()
        ->and($upload->hasFile('digit', '0', 'zero.txt'))->toBeTrue()
        ->and($next->hasFile('doc'))->toBeFalse();
});

it('keeps factory, pending request and response macros separate', function () {
    Factory::mixin(new class
    {
        protected function testApi()
        {
            return fn () => $this->baseUrl('https://api.test')->withToken('macro');
        }
    });
    PendingRequest::macro('testHeaders', fn () => $this->acceptJson());
    Response::macro('testStatus', fn () => $this->status());

    $this->factory->fake();
    $response = $this->factory->testApi()->testHeaders()->get('/one');
    $this->factory->get('https://api.test/two');

    expect($response->testStatus())->toBe(200)
        ->and(Response::hasMacro('testApi'))->toBeFalse();
    $this->factory->assertSent(fn (Request $request) => $request->url() === 'https://api.test/one'
        && $request->hasHeader('authorization', 'Bearer macro')
        && $request->hasHeader('Accept', 'application/json'));
    $this->factory->assertSent(fn (Request $request) => $request->url() === 'https://api.test/two'
        && ! $request->hasHeader('Authorization'));
});

it('preserves static and instance macros when mixin replacement is disabled', function () {
    Factory::macro('testStatic', static fn () => 'first');
    Factory::mixin(new class
    {
        public function testStatic()
        {
            return fn () => 'second';
        }
    }, false);

    expect($this->factory->testStatic())->toBe('first')
        ->and(Factory::testStatic())->toBe('first');
});

it('exposes raw bodies to request assertions', function (string $method, string $body, string $type, array $data) {
    $this->factory->fake()->withBody($body, $type)->$method('https://api.test');

    expect($this->factory->recorded()->first()[0]->data())->toBe($data);
})->with([
    'JSON' => ['post', '{"name":"Ada"}', 'application/json', ['name' => 'Ada']],
    'form' => ['put', 'page=2', 'application/x-www-form-urlencoded', ['page' => '2']],
]);

it('exposes HEAD query data as read-only request offsets', function () {
    $this->factory->fake()->head('https://api.test/head?sort=asc');
    $request = $this->factory->recorded()->first()[0];

    expect($request->data())->toBe(['sort' => 'asc']);
    expect(function () use ($request) {
        unset($request['sort']);
    })->toThrow(LogicException::class);
});

it('exposes read-only response offsets', function () {
    $response = $this->factory->fake(['*' => ['id' => 42]])->get('https://api.test');

    expect($response['id'])->toBe(42)
        ->and(fn () => $response['id'] = 7)->toThrow(LogicException::class);
});

function uploadStream(string $contents)
{
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, $contents);
    rewind($stream);

    return $stream;
}

function uploadAttempts(PendingRequest $client): array
{
    $sent = [];
    $transport = function ($request) use (&$sent) {
        $sent[] = $request->getBody()->getContents();

        return Create::promiseFor(new PsrResponse(count($sent) === 1 ? 503 : 200));
    };

    $client->withOptions(['handler' => $transport])->retry(2)->post('https://api.test/upload');

    return $sent;
}
