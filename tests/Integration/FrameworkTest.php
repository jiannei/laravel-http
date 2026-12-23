<?php

namespace Jiannei\LaravelHttp\Tests\Integration;

use Illuminate\Support\Facades\Http as NativeHttp;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Providers\LaravelServiceProvider;
use Jiannei\LaravelHttp\Support\Facades\Http;
use Orchestra\Testbench\TestCase;

class FrameworkTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LaravelServiceProvider::class];
    }

    public function testApplicationResolvesTheFacadeAndInjectedFactoryTogether()
    {
        Http::fakeSequence()->pushStatus(503)->push(['ok' => true]);
        $client = $this->app->make(Factory::class);
        $this->assertSame($client, Http::getFacadeRoot());
        $this->assertTrue($client->retry(2)->get('https://api.test')['ok']);
        Http::assertSentCount(2);
    }

    public function testNativeClientIsNotReplaced()
    {
        if (! class_exists(NativeHttp::class)) {
            $this->assertFalse(class_exists('Illuminate\\Http\\Client\\Factory'));

            return;
        }

        $this->assertNotSame(Http::getFacadeRoot(), NativeHttp::getFacadeRoot());
        Http::fake(['*' => Http::response('package')]);
        // The Laravel 7 native response helper requires Promises 1.x.
        NativeHttp::fake(function () {
            return Factory::response('native');
        });

        $this->assertSame('native', NativeHttp::get('https://api.test')->body());
        Http::assertNothingSent();
        $this->assertSame('package', Http::get('https://api.test')->body());
        NativeHttp::assertSentCount(1);
        Http::assertSentCount(1);
    }
}
