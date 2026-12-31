<?php

namespace Jiannei\LaravelHttp\Tests\Feature;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\ResponseSequence;
use Jiannei\LaravelHttp\Client\StrayRequestException;
use Jiannei\LaravelHttp\Providers\LaravelServiceProvider;
use Jiannei\LaravelHttp\Support\Facades\Http;

beforeEach(function () {
    $this->previousApp = Facade::getFacadeApplication();
    $this->app = bootHttpApplication();
});

afterEach(function () {
    Facade::clearResolvedInstance(Factory::class);
    Facade::setFacadeApplication($this->previousApp);
});

it('shares fakes and recordings but not credentials between the facade and the injected factory', function () {
    $transport = new MockHandler([new PsrResponse(500)]);
    Http::fakeSequence()->pushStatus(201)->pushStatus(204);
    $factory = $this->app->make(Factory::class);

    expect($factory)->toBe(Http::getFacadeRoot())
        ->and($factory->setHandler($transport)->withToken('one')->post('https://api.test/users')->status())->toBe(201)
        ->and(Http::setHandler($transport)->delete('https://api.test/users/1')->status())->toBe(204)
        ->and($transport)->toHaveCount(1);
    Http::assertSentCount(2);
    Http::assertSequencesAreEmpty();
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer one'));
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && ! $request->hasHeader('Authorization'));
});

it('isolates recorded requests between applications', function () {
    $transport = new MockHandler([new PsrResponse(500)]);
    Http::fake()->setHandler($transport)->get('https://api.test/users');
    expect($transport)->toHaveCount(1);
    Http::assertSentCount(1);

    bootHttpApplication();
    Http::assertNothingSent();
});

it('does not rebind an existing singleton when faking', function () {
    $rebindings = 0;
    $this->app->rebinding(Factory::class, function () use (&$rebindings) {
        $rebindings++;
    });

    Http::fake();

    expect($rebindings)->toBe(0);
});

it('configures the current singleton after the cached factory is replaced or forgotten', function (string $change) {
    $original = Http::getFacadeRoot();
    $rebindings = 0;
    $this->app->rebinding(Factory::class, function () use (&$rebindings) {
        $rebindings++;
    });

    if ($change === 'instance') {
        $replacement = new class extends Factory {};
        $this->app->instance(Factory::class, $replacement);
    } else {
        $this->app->forgetInstance(Factory::class);
    }

    $before = $rebindings;
    $transport = new MockHandler([new PsrResponse(500)]);
    $url = 'https://api.test/hit';
    $miss = 'https://api.test/miss';
    $configured = Http::preventStrayRequests()->fake([$url => 201]);
    $injected = $this->app->make(Factory::class);

    expect($injected->setHandler($transport)->get($url)->status())->toBe(201)
        ->and(fn () => $injected->setHandler($transport)->get($miss))->toThrow(StrayRequestException::class, $miss)
        ->and($transport)->toHaveCount(1)
        ->and($injected)->toBe($configured)
        ->and(Http::getFacadeRoot())->toBe($injected)
        ->and($injected)->not->toBe($original)
        ->and($original->preventingStrayRequests())->toBeFalse()
        ->and($rebindings)->toBe($before);
    if ($change === 'instance') {
        expect($injected)->toBe($replacement);
    }
    Http::assertSentInOrder([$url]);
})->with(['instance', 'forgetInstance']);

it('shares configuration through the host factory alias without detaching it', function (string $binding) {
    $app = new Container;
    $app->{$binding}('host.http', fn () => new class extends Factory {});
    $app->alias('host.http', Factory::class);
    (new LaravelServiceProvider($app))->register();
    Facade::setFacadeApplication($app);
    $rebindings = 0;
    $app->rebinding('host.http', function () use (&$rebindings) {
        $rebindings++;
    });

    Http::assertNothingSent();
    $root = Http::getFacadeRoot();
    expect($app->isShared('host.http'))->toBe($binding === 'singleton');

    $transport = new MockHandler([new PsrResponse(500)]);
    $url = 'https://api.test/hit';
    $miss = 'https://api.test/miss';
    Http::record()->preventStrayRequests()->fake([$url => 201]);
    Http::globalOptions([]);
    $injected = $app->make(Factory::class);

    expect($app->isAlias(Factory::class))->toBeTrue()
        ->and($app->make('host.http'))->toBe($root)
        ->and($injected)->toBe($root)
        ->and($rebindings)->toBe($binding === 'bind' ? 1 : 0)
        ->and($injected->setHandler($transport)->get($url)->status())->toBe(201)
        ->and(fn () => $injected->setHandler($transport)->get($miss))->toThrow(StrayRequestException::class, $miss)
        ->and($transport)->toHaveCount(1);
    Http::assertSentInOrder([$url]);

    $replacement = new Factory;
    $app->instance('host.http', $replacement);
    Http::fakeSequence($url)->pushStatus(202);
    expect($app->make(Factory::class))->toBe($replacement)
        ->and(Http::getFacadeRoot())->toBe($replacement)
        ->and($replacement->setHandler($transport)->get($url)->status())->toBe(202)
        ->and($transport)->toHaveCount(1);
    Http::assertSequencesAreEmpty();
})->with(['bind', 'singleton']);

it('shares a transient host factory after faking', function (string $method, array $arguments, int $status) {
    $this->app->bind(Factory::class, fn () => new class extends Factory {});
    (new LaravelServiceProvider($this->app))->register();

    Http::assertNothingSent();
    $factory = Http::getFacadeRoot();
    expect(is_subclass_of($factory, Factory::class))->toBeTrue()
        ->and($this->app->make(Factory::class))->not->toBe($factory);

    $result = Http::$method(...$arguments);
    if ($method === 'fakeSequence') {
        expect($result)->toBeInstanceOf(ResponseSequence::class);
        $result->pushStatus($status);
    } else {
        expect($result)->toBe($factory);
    }

    $injected = $this->app->make(Factory::class);
    expect($injected)->toBe($factory);
    $transport = new MockHandler([new PsrResponse(500)]);
    $response = $injected->withOptions(['handler' => $transport])->get('https://api.test/users');
    expect($response->status())->toBe($status)->and($transport)->toHaveCount(1);
    Http::assertSentCount(1);
    Http::assertSequencesAreEmpty();
})->with([
    'fake' => ['fake', [], 200],
    'fakeSequence' => ['fakeSequence', ['api.test/*'], 201],
    'stubUrl' => ['stubUrl', fn () => ['api.test/*', Factory::response('', 202)], 202],
]);

it('shares fakes chained from global configuration on host bindings', function (string $binding, string $method) {
    $this->app->{$binding}(Factory::class, fn () => new Factory);
    (new LaravelServiceProvider($this->app))->register();
    $rebindings = 0;
    $this->app->rebinding(Factory::class, function () use (&$rebindings) {
        $rebindings++;
    });
    $transport = new MockHandler([new PsrResponse(500)]);
    $url = 'https://api.test/configured';
    $root = Http::getFacadeRoot();
    $configured = $method === 'globalOptions'
        ? Http::globalOptions([])->fake([$url => 201])
        : Http::$method(fn ($value) => $value)->fake([$url => 201]);
    $injected = $this->app->make(Factory::class);

    expect($configured)->toBe($root)
        ->and($injected)->toBe($root)
        ->and($injected->getGlobalMiddleware())->toHaveCount($method === 'globalOptions' ? 0 : 1)
        ->and($injected->setHandler($transport)->get($url)->status())->toBe(201)
        ->and($transport)->toHaveCount(1)
        ->and($rebindings)->toBe($binding === 'bind' ? 1 : 0);
    Http::assertSentInOrder([$url]);
})->with(['bind', 'singleton'])->with(['globalOptions', 'globalMiddleware', 'globalRequestMiddleware', 'globalResponseMiddleware']);

it('keeps transient bindings for verbs, queries and macros even when they return the factory', function () {
    $transport = new MockHandler([new PsrResponse(202)]);
    $url = 'https://api.test/transient';
    $this->app->bind(Factory::class, fn () => (new Factory)->preventStrayRequests()
        ->allowStrayRequests([$url])->globalOptions(['handler' => $transport]));
    $root = Http::getFacadeRoot();
    Http::macro('factoryProbe', fn () => $this);

    try {
        expect(Http::get($url)->status())->toBe(202)
            ->and($transport)->toHaveCount(0)
            ->and(Http::preventingStrayRequests())->toBeTrue()
            ->and(Http::recorded())->toHaveCount(0)
            ->and(Http::withoutGlobalConfiguration(fn () => $root))->toBe($root)
            ->and(Http::factoryProbe())->toBe($root)
            ->and($this->app->isShared(Factory::class))->toBeFalse()
            ->and($this->app->make(Factory::class))->not->toBe($root);
    } finally {
        Http::flushMacros();
    }
});

it('preserves the host factory binding on registration', function () {
    $app = new Container;
    $factory = new Factory;
    $app->instance(Factory::class, $factory);

    (new LaravelServiceProvider($app))->register();

    expect($app->make(Factory::class))->toBe($factory);
});

it('discovers the provider without registering a global Http alias', function () {
    $package = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true);
    $laravel = $package['extra']['laravel'];

    expect($laravel['providers'])->toBe([LaravelServiceProvider::class])
        ->and($laravel['aliases'] ?? [])->not->toHaveKey('Http');
});

function bootHttpApplication(): Container
{
    $app = new Container;
    (new LaravelServiceProvider($app))->register();
    Facade::clearResolvedInstance(Factory::class);
    Facade::setFacadeApplication($app);

    return $app;
}
