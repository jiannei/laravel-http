<?php

namespace Jiannei\LaravelHttp\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Collection;
use Illuminate\Support\Stringable;
use Illuminate\Support\Uri;
use InvalidArgumentException;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\RequestException;
use Jiannei\LaravelHttp\Client\Response;
use Jiannei\LaravelHttp\Client\ResponseSequence;
use Jiannei\LaravelHttp\Client\StrayRequestException;
use League\Uri\Uri as LeagueUri;
use LogicException;
use OutOfBoundsException;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function () {
    $this->request = new Request(new PsrRequest('GET', 'https://api.test/users?limit=1'));
});

it('blocks unmatched unit requests without changing the default for application factories', function () {
    $url = $this->request->url();
    $transport = new MockHandler([new PsrResponse(202)]);
    $fakes = ['*/other' => 204];
    $this->factory->fake($fakes);

    expect(fn () => $this->factory->setHandler($transport)->get($url))->toThrow(StrayRequestException::class, $url)
        ->and($transport)->toHaveCount(1);
    $this->factory->assertNothingSent();

    $factory = new Factory;
    expect($factory->preventingStrayRequests())->toBeFalse()
        ->and($factory->fake($fakes)->setHandler($transport)->get($url)->status())->toBe(202)
        ->and($transport)->toHaveCount(0);
    $factory->assertSentInOrder([$url]);
});

it('creates PSR responses and promises with the same JSON and normalized header values', function () {
    $headers = [
        'X-Values' => [null, true, false, 0, 1.25, INF, -INF, NAN],
        'X-Empty' => [],
        'X-Single' => class_exists(Stringable::class) ? new Stringable('test') : 'test',
    ];
    $psr = Factory::psr7Response([], 202, $headers);
    $promise = Factory::response([], 202, $headers);

    expect($psr)->toBeInstanceOf(PsrResponse::class)
        ->and($psr->getStatusCode())->toBe(202)
        ->and((string) $psr->getBody())->toBe('[]')
        ->and($psr->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and($psr->getHeader('X-Values'))->toBe(['', '1', '', '0', '1.25', 'INF', '-INF', 'NAN'])
        ->and($psr->getHeader('X-Empty'))->toBe([''])
        ->and($psr->getHeader('X-Single'))->toBe(['test'])
        ->and($promise)->toBeInstanceOf(PromiseInterface::class)
        ->and($promise->wait()->getHeaders())->toBe($psr->getHeaders());
});

it('keeps fake streams intact and rejects invalid bodies, JSON and header entries', function () {
    $stream = Utils::streamFor('body');
    $resource = fopen('php://temp', 'w+');
    fwrite($resource, 'resource');
    rewind($resource);
    $response = Factory::psr7Response($resource);

    expect(Factory::response($stream)->wait()->getBody())->toBe($stream)
        ->and((string) $response->getBody())->toBe('resource')
        ->and(fn () => Factory::response(123))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Factory::psr7Response(["\xFF"]))->toThrow(InvalidArgumentException::class, 'HTTP fake response body could not be JSON encoded.')
        ->and(fn () => Factory::response(null, 200, ['X-Invalid' => [['nested']]]))->toThrow(InvalidArgumentException::class);
});

it('builds a throwable request failure without throwing or inferring a status', function () {
    $error = Factory::failedRequest(['message' => 'invalid'], 422, ['X-ID' => 42]);

    expect($error)->toBeInstanceOf(RequestException::class)
        ->and($error->response->status())->toBe(422)
        ->and($error->response->json())->toBe(['message' => 'invalid'])
        ->and($error->response->header('X-ID'))->toBe('42')
        ->and(Factory::failedRequest()->response->status())->toBe(200);
});

it('filters falsey callback results before selecting the next URL fake', function ($value) {
    $fallback = $this->factory->sequence()->pushStatus(204);
    $this->factory->fake(['*/users*' => fn () => $value, '*' => $fallback]);
    $response = $this->factory->setHandler(new MockHandler)->get($this->request->url());

    expect($response->status())->toBe(204)->and($fallback->isEmpty())->toBeTrue();
    $this->factory->assertSentCount(1);
})->with([[''], ['0'], [0]]);

it('stops matching fakes at an already rejected connection even after a success', function ($sequence, $async) {
    $before = $this->factory->sequence()->pushStatus(201);
    $after = $this->factory->sequence()->pushStatus(202);
    $failure = $sequence ? $this->factory->sequence()->pushFailedConnection('offline') : Factory::failedConnection('offline');
    $this->factory->fake(['api.test/users*' => $before, '*/users*' => $failure, '*' => $after]);
    $client = $this->factory->async($async);
    if ($async) {
        expect($client->get($this->request->url())->wait())->toBeInstanceOf(ConnectionException::class);
        $this->factory->assertNothingSent();
    } else {
        expect(fn () => $client->get($this->request->url()))->toThrow(ConnectionException::class, 'offline');
        $this->factory->assertSentInOrder([fn ($request, $response) => $response === null]);
    }
    expect($before->isEmpty())->toBeTrue()->and($after->isEmpty())->toBeFalse();
    if ($sequence) {
        expect($failure->isEmpty())->toBeTrue();
    }
})->with([true, false])->with([true, false]);

it('returns a rejection bound to the outgoing request rather than throwing in the fake', function () {
    $failure = Factory::failedConnection();
    $promise = $failure($this->request);
    expect($promise)->toBeInstanceOf(PromiseInterface::class)
        ->and($promise->getState())->toBe('rejected');

    try {
        $promise->wait();
        $this->fail('Expected the connection promise to reject.');
    } catch (ConnectException $e) {
        expect($e->getRequest())->toBe($this->request->toPsrRequest())
            ->and($e->getMessage())->toContain('Could not resolve host: api.test')
            ->and($e->getMessage())->toContain($this->request->url());
    }
});

it('consumes request-aware sequence callbacks and failed connections before the default', function () {
    $sequence = $this->factory->sequence()
        ->pushResponse(fn (Request $request) => Factory::response($request->url()))
        ->pushFailedConnection('offline');

    expect(fn () => $this->factory->assertSequencesAreEmpty())->toThrow(AssertionFailedError::class)
        ->and((string) $sequence($this->request)->wait()->getBody())->toBe($this->request->url())
        ->and(fn () => $sequence($this->request)->wait())->toThrow(ConnectException::class, 'offline')
        ->and(fn () => $sequence($this->request))->toThrow(OutOfBoundsException::class);
    $sequence->whenEmpty(fn () => Factory::response('fallback', 203));
    expect($sequence($this->request)->wait()->getStatusCode())->toBe(203)
        ->and($sequence($this->request)->wait()->getStatusCode())->toBe(203);
    $this->factory->assertSequencesAreEmpty();
});

it('records only after opt-in and checks exact order, count and nullable responses', function () {
    $response = new Response(Factory::psr7Response('ok'));
    $failed = new Request(new PsrRequest('POST', 'https://api.test/failed'));
    $this->factory->recordRequestResponsePair($this->request, $response);
    $this->factory->assertNothingSent();
    $this->factory->record()->recordRequestResponsePair($this->request, $response);
    $this->factory->record()->recordRequestResponsePair($failed, null);

    $missing = fn (Request $request, ?Response $response) => $request === $failed && $response === null;
    $this->factory->assertSentInOrder([$this->request->url(), $missing]);
    $this->factory->assertSent($missing);
    $this->factory->assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
    expect($this->factory->recorded($missing))->toBeInstanceOf(Collection::class)
        ->and($this->factory->recorded($missing)->first())->toBe([$failed, null])
        ->and(fn () => $this->factory->assertSentInOrder([$this->request->url()]))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->factory->assertSentInOrder([$this->request->url(), $this->request->url()]))
        ->toThrow(AssertionFailedError::class, 'An expected request (#2) was not recorded.');

    $this->factory->fake([])->assertNothingSent();
});

it('restores nested global configuration after exceptions without disabling the guard', function () {
    $outer = fn ($next) => $next;
    $inner = fn ($next) => $next;
    $factory = $this->factory->globalMiddleware($outer)->preventStrayRequests();
    $result = $factory->withoutGlobalConfiguration(function () use ($factory, $inner) {
        expect($factory->getGlobalMiddleware())->toBe([])
            ->and($factory->preventingStrayRequests())->toBeTrue();
        $factory->globalMiddleware($inner);
        $callback = function () use ($factory) {
            expect($factory->getGlobalMiddleware())->toBe([]);
            throw new StrayRequestException('https://api.test/blocked');
        };
        expect(fn () => $factory->withoutGlobalConfiguration($callback))
            ->toThrow(StrayRequestException::class, 'Attempted request to [https://api.test/blocked] without a matching fake.');

        return $factory->getGlobalMiddleware();
    });

    expect($result)->toBe([$inner])
        ->and($factory->getGlobalMiddleware())->toBe([$outer])
        ->and($factory->allowStrayRequests([])->preventingStrayRequests())->toBeTrue()
        ->and($factory->allowStrayRequests()->preventingStrayRequests())->toBeFalse();
});

it('keeps attributes separate from the body and requires a compatible host URI implementation', function () {
    $request = $this->request->withData(['id' => 3]);
    expect($request->attributes())->toBe([])
        ->and($request->setRequestAttributes(['id' => 7]))->toBe($request)
        ->and($request->attributes())->toBe(['id' => 7])
        ->and($request['id'])->toBe(3)
        ->and($request->setRequestAttributes(['trace' => 'a'])->attributes())->toBe(['trace' => 'a']);

    if (method_exists(Uri::class, 'of') && class_exists(LeagueUri::class)) {
        expect($request->uri())->toBeInstanceOf(Uri::class)
            ->and((string) $request->uri())->toBe($request->url());
    } else {
        expect(fn () => $request->uri())->toThrow(LogicException::class, 'Illuminate\Support\Uri');
    }
});

it('prioritizes factory macros and isolates and flushes request and sequence macros', function () {
    Factory::macro('getOptions', fn () => $this->preventingStrayRequests());
    Request::macro('describeStub', fn () => $this->method());
    ResponseSequence::macro('describeStub', static fn () => static::class);

    try {
        expect($this->factory->preventStrayRequests()->getOptions())->toBeTrue()
            ->and($this->request->describeStub())->toBe('GET')
            ->and($this->factory->sequence()->describeStub())->toBe(ResponseSequence::class);
        Request::flushMacros();
        expect(Request::hasMacro('describeStub'))->toBeFalse()
            ->and(ResponseSequence::hasMacro('describeStub'))->toBeTrue()
            ->and(Factory::hasMacro('getOptions'))->toBeTrue();
    } finally {
        Factory::flushMacros();
        Request::flushMacros();
        ResponseSequence::flushMacros();
    }
});
