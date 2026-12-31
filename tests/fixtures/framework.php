<?php

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Foundation\Providers\FoundationServiceProvider;
use Illuminate\Http\Client as NativeClient;
use Illuminate\Http\Request as ServerRequest;
use Illuminate\Http\Response as ServerResponse;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http as NativeHttp;
use Illuminate\Translation\TranslationServiceProvider;
use Jiannei\LaravelHttp\Client\Batch;
use Jiannei\LaravelHttp\Client\Events;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Support\Facades\Http;

require getcwd().'/vendor/autoload.php';

// Keep Laravel's generated provider and services caches local to this example.
$files = new Filesystem;
$base = sys_get_temp_dir().'/http-app-'.bin2hex(random_bytes(12));
mkdir($base.'/bootstrap/cache', 0700, true);

try {
    $app = new Application($base);
    $laravel13 = version_compare(Application::VERSION, '13.0.0', '>=');
    // Carbon's discovered provider resolves the translator when Laravel 5.5 boots.
    $providers = [TranslationServiceProvider::class];
    if ($laravel13) {
        // Let Laravel register its own HTTP singleton and scoped deferred callbacks.
        $providers[] = FoundationServiceProvider::class;
    }
    $app->instance('files', $files);
    $app->instance('config', new Repository(['app' => [
        'providers' => $providers,
        'locale' => 'en',
        'fallback_locale' => 'en',
    ]]));
    $manifest = new PackageManifest($files, getcwd(), $app->getCachedPackagesPath());
    $app->instance(PackageManifest::class, $manifest);
    Facade::setFacadeApplication($app);
    $app->registerConfiguredProviders();
    $app->boot();

    // The parent checks that the sentinel response was never consumed.
    $transport = new MockHandler([new PsrResponse(500)]);

    if ($argv[1] === 'factory') {
        $shared = $app->isShared(Factory::class);
        Http::fakeSequence()->pushStatus(503)->push(['ok' => true]);
        $factory = $app->make(Factory::class);
        $response = $factory->retry(2)->setHandler($transport)->get('https://api.test');

        echo json_encode([
            'providers' => $manifest->providers(),
            'testingTools' => class_exists('Pest\TestSuite') || class_exists('PHPUnit\Framework\Assert'),
            'shared' => $shared,
            'sameFactory' => Http::getFacadeRoot() === $factory,
            'ok' => $response['ok'],
            'attempts' => $factory->recorded()->count(),
            'transportCalls' => 1 - count($transport),
        ]);
    } elseif ($argv[1] === 'native') {
        $loopbackCalls = 0;
        $result = [
            'version' => Application::VERSION,
            'nativeFacade' => class_exists(NativeHttp::class),
            'nativeFactory' => class_exists(NativeClient\Factory::class),
        ];
        if ($laravel13) {
            $native = $app->make(NativeClient\Factory::class);
            $package = $app->make(Factory::class);
            $events = [];
            $app['events']->listen([
                NativeClient\Events\RequestSending::class,
                NativeClient\Events\ResponseReceived::class,
                NativeClient\Events\ConnectionFailed::class,
                Events\RequestSending::class,
                Events\ResponseReceived::class,
                Events\ConnectionFailed::class,
            ], function ($event) use (&$events) {
                $events[] = [get_class($event), $event->request->header('X-Client')[0]];
            });

            Http::macro('clientProbe', function () {
                return $this->withHeader('X-Client', 'package');
            });
            $result['nativeSawPackageMacro'] = NativeHttp::hasMacro('clientProbe');
            NativeHttp::macro('clientProbe', function () {
                return $this->withHeader('X-Client', 'native');
            });

            Http::preventStrayRequests();
            $result['packageGuard'] = $package->preventingStrayRequests();
            $result['nativeGuardBefore'] = $native->preventingStrayRequests();
            NativeHttp::preventStrayRequests();
            Http::fake(['*/ok' => Http::response('package'), '*/offline' => Http::failedConnection()]);
            NativeHttp::fake(['*/ok' => NativeHttp::response('native'), '*/offline' => NativeHttp::failedConnection()]);
            $result['factoryTypes'] = [get_class($native), get_class($package)];
            $result['sameFactory'] = Http::getFacadeRoot() === NativeHttp::getFacadeRoot();
            $result['nativeShared'] = NativeHttp::getFacadeRoot() === $native;
            $result['packageShared'] = Http::getFacadeRoot() === $package;

            $result['nativeBody'] = $native->clientProbe()->setHandler($transport)->get('https://api.test/ok')->body();
            $result['packageRequestsBefore'] = Http::recorded()->count();
            $result['packageBody'] = $package->clientProbe()->setHandler($transport)->get('https://api.test/ok')->body();
            $result['nativeRequests'] = NativeHttp::recorded()->count();
            $result['packageRequests'] = Http::recorded()->count();

            $result['errors'] = [];
            foreach ([$native, $package] as $client) {
                try {
                    $client->clientProbe()->setHandler($transport)->get('https://api.test/offline');
                } catch (Exception $e) {
                    $result['errors'][] = get_class($e);
                }
            }
            $record = function ($pair) {
                return [$pair[0]->url(), $pair[0]->header('X-Client')[0], $pair[1] === null ? null : $pair[1]->body()];
            };
            $result['uri'] = (string) Http::recorded()->first()[0]->uri();
            $result['nativeRecords'] = NativeHttp::recorded()->map($record)->all();
            $result['packageRecords'] = Http::recorded()->map($record)->all();
            $result['events'] = $events;
        } elseif ($result['nativeFacade']) {
            $result['sameFactory'] = Http::getFacadeRoot() === NativeHttp::getFacadeRoot();
            Http::fake(['*' => Http::response('package')]);
            // Laravel 7's native response helper requires Promises 1.x.
            NativeHttp::fake(function () {
                return Factory::response('native');
            });

            // Keep Laravel 7's native fake stack intact and count any connections on loopback.
            $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            if (! $listener) {
                throw new RuntimeException($error, $errno);
            }
            try {
                $url = 'http://'.stream_socket_get_name($listener, false).'/probe';
                $result['nativeBody'] = NativeHttp::withOptions([
                    'proxy' => '', 'allow_redirects' => false, 'timeout' => 1,
                ])->get($url)->body();
                $result['packageRequestsBefore'] = Http::recorded()->count();
                $result['packageBody'] = Http::setHandler($transport)->get($url)->body();
                while ($connection = @stream_socket_accept($listener, 0)) {
                    $loopbackCalls++;
                    fclose($connection);
                }
            } finally {
                fclose($listener);
            }
            $result['nativeRequests'] = NativeHttp::recorded(function () {
                return true;
            })->count();
            $result['packageRequests'] = Http::recorded()->count();
        }
        $result['transportCalls'] = $loopbackCalls + 1 - count($transport);
        echo json_encode($result);
    } elseif ($argv[1] === 'defer') {
        $hits = [];
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$hits) {
            $hits[] = $request->url();

            return Http::response('deferred');
        });
        $batch = Http::batch(function (Batch $batch) use ($transport) {
            $batch->as('item')->setHandler($transport)->get('https://api.test/deferred');
        });
        $snapshot = function () use ($batch, &$hits, $transport) {
            return [
                'hits' => $hits,
                'recorded' => Http::recorded()->map(function ($pair) {
                    return [$pair[0]->method(), $pair[0]->url(), $pair[1]->body()];
                })->all(),
                'pending' => $batch->pendingRequests,
                'finished' => $batch->finished(),
                'transportCalls' => 1 - count($transport),
            ];
        };

        $result = ['version' => Application::VERSION];
        if ($laravel13) {
            $callbacks = $app->make(DeferredCallbackCollection::class);
            $callback = $batch->defer();
            $result['type'] = get_class($callback);
            $result['queued'] = count($callbacks) === 1 && $callbacks->first() === $callback;
            $result['before'] = $snapshot();
            $app->make(InvokeDeferredCallbacks::class)->terminate(ServerRequest::create('/'), new ServerResponse);
            $result['after'] = $snapshot();
            $result['remaining'] = count($callbacks);
        } else {
            try {
                $batch->defer();
                throw new RuntimeException('Expected defer() to reject a host without deferred callbacks.');
            } catch (LogicException $e) {
                $result['error'] = $e->getMessage();
            }
            $result['before'] = $snapshot();
        }
        echo json_encode($result);
    } else {
        throw new InvalidArgumentException('Unknown framework scenario: '.$argv[1]);
    }
} finally {
    $files->deleteDirectory($base);
}
