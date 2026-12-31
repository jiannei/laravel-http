<?php

namespace Jiannei\LaravelHttp\Tests\Integration;

use Illuminate\Http\Client as NativeClient;
use Illuminate\Support\Defer\DeferredCallback;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Events;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Providers\LaravelServiceProvider;

it('discovers the provider and shares retries between the facade and the injected factory without dev dependencies', function () {
    $app = runHttpFixture('framework', 'factory');

    expect($app['providers'])->toContain(LaravelServiceProvider::class)
        ->and($app['testingTools'])->toBeFalse()
        ->and($app['shared'])->toBeTrue()
        ->and($app['sameFactory'])->toBeTrue()
        ->and($app['ok'])->toBeTrue()
        ->and($app['attempts'])->toBe(2)
        ->and($app['transportCalls'])->toBe(0);
});

it('leaves the native Laravel HTTP client and its fakes independent', function () {
    $app = runHttpFixture('framework', 'native');
    $hasNativeClient = version_compare($app['version'], '7.0.0', '>=');

    expect($app['nativeFacade'])->toBe($hasNativeClient)
        ->and($app['nativeFactory'])->toBe($hasNativeClient)
        ->and($app['transportCalls'])->toBe(0);

    if ($hasNativeClient) {
        expect($app['sameFactory'])->toBeFalse()
            ->and($app['nativeBody'])->toBe('native')
            ->and($app['packageRequestsBefore'])->toBe(0)
            ->and($app['packageBody'])->toBe('package')
            ->and($app['nativeRequests'])->toBe(1)
            ->and($app['packageRequests'])->toBe(1);
    }

    if (version_compare($app['version'], '13.0.0', '>=')) {
        expect($app['factoryTypes'])->toBe([NativeClient\Factory::class, Factory::class])
            ->and($app['uri'])->toBe('https://api.test/ok')
            ->and($app['nativeShared'])->toBeTrue()
            ->and($app['packageShared'])->toBeTrue()
            ->and($app['packageGuard'])->toBeTrue()
            ->and($app['nativeGuardBefore'])->toBeFalse()
            ->and($app['nativeSawPackageMacro'])->toBeFalse()
            ->and($app['errors'])->toBe([NativeClient\ConnectionException::class, ConnectionException::class])
            ->and($app['nativeRecords'])->toBe([
                ['https://api.test/ok', 'native', 'native'],
                ['https://api.test/offline', 'native', null],
            ])->and($app['packageRecords'])->toBe([
                ['https://api.test/ok', 'package', 'package'],
                ['https://api.test/offline', 'package', null],
            ])->and($app['events'])->toBe([
                [NativeClient\Events\RequestSending::class, 'native'],
                [NativeClient\Events\ResponseReceived::class, 'native'],
                [Events\RequestSending::class, 'package'],
                [Events\ResponseReceived::class, 'package'],
                [NativeClient\Events\RequestSending::class, 'native'],
                [NativeClient\Events\ConnectionFailed::class, 'native'],
                [Events\RequestSending::class, 'package'],
                [Events\ConnectionFailed::class, 'package'],
            ]);
    }
});

it('defers a batch until Laravel terminates the response or rejects an unsupported host without sending', function () {
    $app = runHttpFixture('framework', 'defer');

    expect($app['before'])->toBe([
        'hits' => [],
        'recorded' => [],
        'pending' => 1,
        'finished' => false,
        'transportCalls' => 0,
    ]);

    if (version_compare($app['version'], '13.0.0', '<')) {
        expect($app['error'])->toContain('Deferring HTTP batches');

        return;
    }

    expect($app['type'])->toBe(DeferredCallback::class)
        ->and($app['queued'])->toBeTrue()
        ->and($app['after'])->toBe([
            'hits' => ['https://api.test/deferred'],
            'recorded' => [['GET', 'https://api.test/deferred', 'deferred']],
            'pending' => 0,
            'finished' => true,
            'transportCalls' => 0,
        ])->and($app['remaining'])->toBe(0);
});
