<?php

namespace Jiannei\LaravelHttp\Tests\Feature;


use GuzzleHttp\Handler\MockHandler;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\ResponseSequence;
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
    Http::fakeSequence()->pushStatus(201)->pushStatus(204);
    $factory = $this->app->make(Factory::class);

    expect($factory)->toBe(Http::getFacadeRoot())
        ->and($factory->withToken('one')->post('https://api.test/users')->status())->toBe(201)
        ->and(Http::delete('https://api.test/users/1')->status())->toBe(204);
    Http::assertSentCount(2);
    Http::assertSequencesAreEmpty();
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer one'));
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && ! $request->hasHeader('Authorization'));
});

it('isolates recorded requests between applications', function () {
    Http::fake()->get('https://api.test/users');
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
    $response = $injected->withOptions(['handler' => new MockHandler])->get('https://api.test/users');
    expect($response->status())->toBe($status);
    Http::assertSentCount(1);
    Http::assertSequencesAreEmpty();
})->with([
    'fake' => ['fake', [], 200],
    'fakeSequence' => ['fakeSequence', ['api.test/*'], 201],
    'stubUrl' => ['stubUrl', fn () => ['api.test/*', Factory::response('', 202)], 202],
]);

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
