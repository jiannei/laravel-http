<?php

namespace Jiannei\LaravelHttp\Tests\Integration;

use Jiannei\LaravelHttp\Providers\LaravelServiceProvider;

it('discovers the provider and shares retries between the facade and the injected factory without dev dependencies', function () {
    $app = runHttpFixture('framework', 'factory');

    expect($app['providers'])->toContain(LaravelServiceProvider::class)
        ->and($app['testingTools'])->toBeFalse()
        ->and($app['shared'])->toBeTrue()
        ->and($app['sameFactory'])->toBeTrue()
        ->and($app['ok'])->toBeTrue()
        ->and($app['attempts'])->toBe(2);
});

it('leaves the native Laravel HTTP client and its fakes independent', function () {
    $app = runHttpFixture('framework', 'native');
    $hasNativeClient = version_compare($app['version'], '7.0.0', '>=');

    expect($app['nativeFacade'])->toBe($hasNativeClient)
        ->and($app['nativeFactory'])->toBe($hasNativeClient);

    if ($hasNativeClient) {
        expect($app['sameFactory'])->toBeFalse()
            ->and($app['nativeBody'])->toBe('native')
            ->and($app['packageRequestsBefore'])->toBe(0)
            ->and($app['packageBody'])->toBe('package')
            ->and($app['nativeRequests'])->toBe(1)
            ->and($app['packageRequests'])->toBe(1);
    }
});
