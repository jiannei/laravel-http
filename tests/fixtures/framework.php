<?php

use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http as NativeHttp;
use Illuminate\Translation\TranslationServiceProvider;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Support\Facades\Http;

require getcwd().'/vendor/autoload.php';

// Keep Laravel's generated provider and services caches local to this example.
$files = new Filesystem;
$base = sys_get_temp_dir().'/http-app-'.bin2hex(random_bytes(12));
mkdir($base.'/bootstrap/cache', 0700, true);

try {
    $app = new Application($base);
    // Carbon's discovered provider resolves the translator when Laravel 5.5 boots.
    $app->instance('files', $files);
    $app->instance('config', new Repository(['app' => [
        'providers' => [TranslationServiceProvider::class],
        'locale' => 'en',
        'fallback_locale' => 'en',
    ]]));
    $manifest = new PackageManifest($files, getcwd(), $app->getCachedPackagesPath());
    $app->instance(PackageManifest::class, $manifest);
    Facade::setFacadeApplication($app);
    $app->registerConfiguredProviders();
    $app->boot();

    if ($argv[1] === 'factory') {
        $shared = $app->isShared(Factory::class);
        Http::fakeSequence()->pushStatus(503)->push(['ok' => true]);
        $factory = $app->make(Factory::class);
        $response = $factory->retry(2)->get('https://api.test');

        echo json_encode([
            'providers' => $manifest->providers(),
            'testingTools' => class_exists('Pest\TestSuite') || class_exists('PHPUnit\Framework\Assert'),
            'shared' => $shared,
            'sameFactory' => Http::getFacadeRoot() === $factory,
            'ok' => $response['ok'],
            'attempts' => $factory->recorded()->count(),
        ]);
    } elseif ($argv[1] === 'native') {
        $result = [
            'version' => Application::VERSION,
            'nativeFacade' => class_exists(NativeHttp::class),
            'nativeFactory' => class_exists('Illuminate\Http\Client\Factory'),
        ];
        if ($result['nativeFacade']) {
            $result['sameFactory'] = Http::getFacadeRoot() === NativeHttp::getFacadeRoot();
            Http::fake(['*' => Http::response('package')]);
            // Laravel 7's native response helper requires Promises 1.x.
            NativeHttp::fake(function () {
                return Factory::response('native');
            });
            $result['nativeBody'] = NativeHttp::get('https://api.test')->body();
            $result['packageRequestsBefore'] = Http::recorded()->count();
            $result['packageBody'] = Http::get('https://api.test')->body();
            $result['nativeRequests'] = NativeHttp::recorded(function () {
                return true;
            })->count();
            $result['packageRequests'] = Http::recorded()->count();
        }
        echo json_encode($result);
    } else {
        throw new InvalidArgumentException('Unknown framework scenario: '.$argv[1]);
    }
} finally {
    $files->deleteDirectory($base);
}
