<?php

namespace Jiannei\LaravelHttp\Tests\Feature;

use GuzzleHttp\Handler\MockHandler;
use Illuminate\Container\Container;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Providers\LaravelServiceProvider;
use Jiannei\LaravelHttp\Support\Facades\Http;
use Jiannei\LaravelHttp\Tests\TestCase;

class ServiceProviderTest extends TestCase
{
    public function testFacadeAndInjectedFactoryShareFakesButNotRequestOptions()
    {
        $this->withApplication(function (Container $app) {
            Http::fakeSequence()->pushStatus(201)->pushStatus(204);
            $this->assertSame(Http::getFacadeRoot(), $app->make(Factory::class));
            $this->assertSame(201, $app->make(Factory::class)->post('https://api.test/users')->status());
            $this->assertSame(204, Http::delete('https://api.test/users/1')->status());
            Http::assertSentCount(2);
            Http::assertSequencesAreEmpty();
        });
        $this->withApplication(function () {
            Http::assertNothingSent();
        });
    }

    public function testFakingDoesNotRebindAnExistingSingleton()
    {
        $this->withApplication(function (Container $app) {
            $rebindings = 0;
            $app->rebinding(Factory::class, function () use (&$rebindings) {
                $rebindings++;
            });

            Http::fake();
            $this->assertSame(0, $rebindings);
        });
    }

    public function testFakeSharesTheHostsFactoryWithSubsequentResolutions()
    {
        $this->assertFakeIsShared(function (Factory $factory) {
            $this->assertSame($factory, Http::fake());
        }, 200);
    }

    public function testFakeSequenceSharesTheHostsFactoryAndReturnsTheSequence()
    {
        $this->assertFakeIsShared(function () {
            Http::fakeSequence('api.test/*')->pushStatus(201);
        }, 201);
    }

    public function testStubUrlSharesTheHostsFactoryWithSubsequentResolutions()
    {
        $this->assertFakeIsShared(function (Factory $factory) {
            $this->assertSame($factory, Http::stubUrl('api.test/*', Http::response('', 202)));
        }, 202);
    }

    public function testRegistrationDoesNotOverwriteAHistoricalBindingOrGlobalAlias()
    {
        $app = new Container;
        $factory = new Factory;
        $app->instance(Factory::class, $factory);
        (new LaravelServiceProvider($app))->register();
        $this->assertSame($factory, $app->make(Factory::class));

        $package = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true);
        $this->assertSame([LaravelServiceProvider::class], $package['extra']['laravel']['providers']);
        $this->assertArrayNotHasKey('Http', $package['extra']['laravel']['aliases'] ?? []);
    }

    private function assertFakeIsShared(callable $enableFake, $expectedStatus)
    {
        $this->withApplication(function (Container $app) use ($enableFake, $expectedStatus) {
            $app->bind(Factory::class, function () {
                return new class extends Factory {};
            });
            (new LaravelServiceProvider($app))->register();

            Http::assertNothingSent();
            $factory = Http::getFacadeRoot();
            $this->assertTrue(is_subclass_of($factory, Factory::class));
            $this->assertNotSame($factory, $app->make(Factory::class));

            $enableFake($factory);

            $injected = $app->make(Factory::class);
            $this->assertSame($factory, $injected);
            $response = $injected->withOptions(['handler' => new MockHandler])->get('https://api.test/users');
            $this->assertSame($expectedStatus, $response->status());
            Http::assertSentCount(1);
            Http::assertSequencesAreEmpty();
        });
    }
}
