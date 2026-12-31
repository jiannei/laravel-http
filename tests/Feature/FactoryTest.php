<?php

namespace Jiannei\LaravelHttp\Tests\Feature;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Events\ConnectionFailed;
use Jiannei\LaravelHttp\Client\Events\RequestSending;
use Jiannei\LaravelHttp\Client\Events\ResponseReceived;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\Response;
use Jiannei\LaravelHttp\Client\StrayRequestException;
use Jiannei\LaravelHttp\Providers\LaravelServiceProvider;
use Jiannei\LaravelHttp\Support\Facades\Http;

beforeEach(function () {
    $this->previousApp = Facade::getFacadeApplication();
    $this->app = new Container;
    Facade::clearResolvedInstance(Factory::class);
    Facade::setFacadeApplication($this->app);
    (new LaravelServiceProvider($this->app))->register();
});

afterEach(function () {
    Facade::clearResolvedInstance(Factory::class);
    Facade::setFacadeApplication($this->previousApp);
});

it('resolves the optional host dispatcher only when the factory is resolved', function (string $binding) {
    $dispatcher = $this->createStub(Dispatcher::class);
    $this->app->instance($binding, $dispatcher);

    expect((new Factory)->getDispatcher())->toBeNull()
        ->and(Http::getDispatcher())->toBe($dispatcher)
        ->and($this->app->make(Factory::class)->getDispatcher())->toBe($dispatcher);
})->with([Dispatcher::class, 'events']);

it('shares a transient factory when enabling the guard and honors the distinct sequence parameter names', function () {
    $this->app->bind(Factory::class, fn () => new Factory);
    $original = Http::getFacadeRoot();
    expect($original->getDispatcher())->toBeNull()
        ->and($original->preventingStrayRequests())->toBeFalse()
        ->and(Http::preventStrayRequests())->toBe($original);
    $injected = $this->app->make(Factory::class);
    expect($injected)->toBe($original)
        ->and($injected->preventingStrayRequests())->toBeTrue();

    $facadeArgs = PHP_VERSION_ID >= 80000 ? ['urlPattern' => '*/one'] : ['*/one'];
    $factoryArgs = PHP_VERSION_ID >= 80000 ? ['url' => '*/two'] : ['*/two'];
    Http::fakeSequence(...$facadeArgs)->pushStatus(201);
    $injected->fakeSequence(...$factoryArgs)->pushStatus(202);
    expect(Http::getFacadeRoot())->toBe($injected)
        ->and(Http::allowStrayRequests())->toBe($injected)
        ->and($injected->preventingStrayRequests())->toBeFalse();
});

it('shares the guard and recorder regardless of which is configured first', function (string $binding, bool $recordFirst) {
    $this->app->{$binding}(Factory::class, fn () => new Factory);
    $rebindings = 0;
    $this->app->rebinding(Factory::class, function () use (&$rebindings) {
        $rebindings++;
    });
    $transport = new MockHandler([new PsrResponse(202)]);
    $url = 'https://api.test/guarded';
    $root = Http::getFacadeRoot();
    $configured = $recordFirst ? Http::record()->preventStrayRequests() : Http::preventStrayRequests()->record();
    $injected = $this->app->make(Factory::class);

    expect($configured)->toBe($root)
        ->and($injected)->toBe($root)
        ->and(fn () => $injected->setHandler($transport)->get($url))->toThrow(StrayRequestException::class, $url)
        ->and($transport)->toHaveCount(1);
    Http::assertNothingSent();

    expect(Http::allowStrayRequests())->toBe($root)
        ->and($this->app->make(Factory::class))->toBe($root)
        ->and($injected->setHandler($transport)->get($url)->status())->toBe(202)
        ->and($transport)->toHaveCount(0)
        ->and($rebindings)->toBe($binding === 'bind' ? 1 : 0);
    Http::assertSentInOrder([$url]);
})->with(['bind', 'singleton'])->with(['record first' => [true], 'guard first' => [false]]);

it('shares a reset even when it is the first call on a guarded host factory', function (string $binding) {
    $this->app->{$binding}(Factory::class, fn () => (new Factory)->preventStrayRequests());
    $rebindings = 0;
    $this->app->rebinding(Factory::class, function () use (&$rebindings) {
        $rebindings++;
    });
    $transport = new MockHandler([new PsrResponse(204)]);
    $root = Http::getFacadeRoot();
    expect(Http::allowStrayRequests()->record())->toBe($root);
    $injected = $this->app->make(Factory::class);

    expect($injected)->toBe($root)
        ->and($injected->preventingStrayRequests())->toBeFalse()
        ->and($injected->setHandler($transport)->get('https://api.test/reset')->status())->toBe(204)
        ->and($transport)->toHaveCount(0)
        ->and($rebindings)->toBe($binding === 'bind' ? 1 : 0);
    Http::assertSentInOrder(['https://api.test/reset']);
})->with(['bind', 'singleton']);

it('does not rebind an existing singleton when sharing the guard or a sequence', function () {
    $rebindings = 0;
    $this->app->rebinding(Factory::class, function () use (&$rebindings) {
        $rebindings++;
    });
    Http::preventStrayRequests();
    Http::fakeSequence();

    expect($rebindings)->toBe(0)
        ->and(Http::getFacadeRoot())->toBe($this->app->make(Factory::class));
});

it('checks each redirect even when the supplied handler already follows redirects', function ($kind, $viaOptions, $mode) {
    $start = 'https://api.test/start';
    $end = 'https://other.test/end';
    $mock = new MockHandler([new PsrResponse(302, ['Location' => $end]), new PsrResponse(200)]);
    $handler = [
        'raw' => $mock,
        'stack' => HandlerStack::create($mock),
        'resolved' => HandlerStack::create($mock)->resolve(),
        'wrapped' => Middleware::redirect()($mock),
    ][$kind];
    Http::preventStrayRequests()->allowStrayRequests($mode === 'allow' ? [$start, $end] : [$start])
        ->fake($mode === 'fake' ? [$end => 202] : []);
    $client = $viaOptions ? Http::withOptions(['handler' => $handler]) : Http::setHandler($handler);

    if ($mode === 'block') {
        expect(fn () => $client->get($start))->toThrow(StrayRequestException::class, $end);
    } elseif ($mode === 'stop') {
        expect($client->withoutRedirecting()->get($start)->status())->toBe(302);
    } else {
        expect($client->get($start)->status())->toBe($mode === 'fake' ? 202 : 200);
    }

    expect(2 - count($mock))->toBe($mode === 'allow' ? 2 : 1);
    Http::assertSentInOrder(in_array($mode, ['fake', 'allow'], true) ? [$start, $end] : [$start]);
})->with(['raw', 'stack', 'resolved', 'wrapped'])->with([true, false])->with(['block', 'fake', 'allow', 'stop']);

it('blocks misses and redirects before the custom handler and only allows full URL patterns', function () {
    $transport = new MockHandler([new PsrResponse(201), new PsrResponse(202)]);
    $get = fn ($url) => Http::withOptions(['handler' => $transport])->get($url);
    $url = 'https://api.test/users/1';
    Http::preventStrayRequests()->fake([]);
    expect(fn () => $get($url))->toThrow(StrayRequestException::class);
    Http::fake(fn () => null);
    Http::fake(fn () => false);
    Http::fake(['*/redirect' => Http::response('', 302, ['Location' => 'https://other.test/miss'])]);
    expect(fn () => $get($url))->toThrow(StrayRequestException::class)
        ->and(fn () => $get('https://api.test/redirect'))->toThrow(StrayRequestException::class, 'https://other.test/miss');

    Http::allowStrayRequests(['https://api.test/users/*']);
    expect(Http::preventingStrayRequests())->toBeTrue()
        ->and(fn () => $get('http://api.test/users/1'))->toThrow(StrayRequestException::class)
        ->and(count($transport))->toBe(2)
        ->and($get($url)->status())->toBe(201);
    Http::allowStrayRequests();
    expect($get('https://other.test/path')->status())->toBe(202);
    Http::preventStrayRequests();
    expect(fn () => $get($url))->toThrow(StrayRequestException::class);
});

it('treats even empty URL shorthand as a hit and validates status codes only on a match', function () {
    $transport = new MockHandler([new PsrResponse(500)]);
    $get = fn ($path) => Http::setHandler($transport)->get('https://api.test/'.$path);
    Http::preventStrayRequests()->fake([
        'api.test/text' => 'strlen',
        '*/empty' => '',
        '*/zero' => '0',
        '*/json' => [],
        '*/accepted' => 202,
        '*/low' => 99,
        '*/high' => 600,
        '*/psr' => new PsrResponse(203),
        '*/response' => new Response(new PsrResponse(204)),
        '*/callable' => new class
        {
            public function __invoke(Request $request)
            {
                return Factory::response($request->method());
            }
        },
    ]);

    expect($get('text')->body())->toBe('strlen')
        ->and($get('empty')->body())->toBe('')
        ->and($get('zero')->body())->toBe('0')
        ->and($get('json')->body())->toBe('[]')
        ->and($get('accepted')->status())->toBe(202)
        ->and($get('psr')->status())->toBe(203)
        ->and($get('response')->status())->toBe(204)
        ->and($get('callable')->body())->toBe('GET')
        ->and(fn () => $get('low'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $get('high'))->toThrow(InvalidArgumentException::class)
        ->and(count($transport))->toBe(1);
    Http::assertSentCount(8);
});

it('resolves nested fakes without waiting for promises or running stats before the other rules', function () {
    $promise = new Promise;
    $stats = 0;
    Http::preventStrayRequests();
    Http::fake(['*' => function (Request $first, array $options) use ($promise) {
        return function (Request $next, array $forwarded) use ($first, $options, $promise) {
            expect($next)->toBe($first)->and($forwarded)->toBe($options);

            return $promise;
        };
    }]);
    Http::fake(function () use ($promise, &$stats) {
        expect($promise->getState())->toBe('pending')->and($stats)->toBe(0);
        $promise->resolve(new PsrResponse(202));

        return false;
    });
    $response = Http::withOptions(['on_stats' => function () use (&$stats) {
        $stats++;
    }])->setHandler(new MockHandler)->get('https://api.test/async');

    expect($response->status())->toBe(202)->and($stats)->toBe(1);
});

it('keeps earlier rules but resets recordings and consumes every overlapping sequence', function () {
    $get = fn () => Http::setHandler(new MockHandler)->get('https://api.test/one');
    $fallback = Http::sequence()->pushStatus(418)->pushStatus(404);
    Http::preventStrayRequests()->fake(['api.test/one' => 'first', '*' => $fallback]);
    expect($get()->body())->toBe('first');
    Http::assertSentCount(1);

    Http::fake(['api.test/one' => 'second']);
    Http::assertNothingSent();
    expect($get()->body())->toBe('first');
    Http::assertSentCount(1);
    Http::assertSequencesAreEmpty();
});

it('applies global middleware and lazy options per request and restores both after a guarded miss', function () {
    $calls = 0;
    Http::globalOptions(function () use (&$calls) {
        return ['headers' => ['X-Call' => (string) ++$calls]];
    })->globalMiddleware(Middleware::mapRequest(fn ($request) => $request->withHeader('X-First', 'one')))
        ->globalRequestMiddleware(fn ($request) => $request->withHeader('X-Second', $request->getHeaderLine('X-First').'-two'))
        ->globalResponseMiddleware(fn ($response) => $response->withHeader('X-Response', 'global'));
    Http::preventStrayRequests()->fake(['api.test/hit' => 'hit']);
    $get = fn ($path) => Http::setHandler(new MockHandler)->get('https://api.test/'.$path);

    expect($calls)->toBe(0)->and($get('hit')->header('X-Response'))->toBe('global');
    $isolated = function () use ($get) {
        expect($get('hit')->header('X-Response'))->toBe('');
        $get('miss');
    };
    expect(fn () => Http::withoutGlobalConfiguration($isolated))->toThrow(StrayRequestException::class)
        ->and($get('hit')->header('X-Response'))->toBe('global')
        ->and($calls)->toBe(2);
    Http::assertSentInOrder([
        fn (Request $request) => $request->hasHeaders(['X-Call' => '1', 'X-Second' => 'one-two']),
        fn (Request $request) => ! $request->hasHeader('X-Call') && ! $request->hasHeader('X-First'),
        fn (Request $request) => $request->hasHeaders(['X-Call' => '2', 'X-Second' => 'one-two']),
    ]);
});

it('shares request attributes, connection failures and nullable records with a legacy dispatcher', function () {
    $dispatcher = new class
    {
        public $events = [];

        public function fire($event)
        {
            $this->events[] = $event;
        }
    };
    $this->app->instance('events', $dispatcher);
    Http::preventStrayRequests();
    Http::fakeSequence()->pushFailedConnection('offline')->pushStatus(202);
    $factory = $this->app->make(Factory::class);
    $url = 'https://api.test/users';
    $request = $factory->withAttributes(['job' => 42])->setHandler(new MockHandler);
    expect(fn () => $request->get($url))->toThrow(ConnectionException::class, 'offline');
    $response = Http::setHandler(new MockHandler)->get($url);

    Http::assertSentInOrder([
        fn (Request $request, $response) => $request->attributes() === ['job' => 42] && $response === null,
        fn (Request $request, Response $response) => $request->attributes() === [] && $response->status() === 202,
    ]);
    expect(array_map('get_class', $dispatcher->events))->toBe([
        RequestSending::class, ConnectionFailed::class, RequestSending::class, ResponseReceived::class,
    ])->and($dispatcher->events[1]->request->attributes())->toBe(['job' => 42])
        ->and($dispatcher->events[1]->exception)->toBeInstanceOf(ConnectionException::class)
        ->and($dispatcher->events[3]->response)->toBe($response);
    Http::assertSequencesAreEmpty();
});
