<?php

// Run from a separate Composer consumer, not from the package checkout.
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\Facades\Facade;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Providers\LaravelServiceProvider;
use Jiannei\LaravelHttp\Support\Facades\Http;

require getcwd().'/vendor/autoload.php';

$cache = tempnam(sys_get_temp_dir(), 'http-manifest-');
try {
    $manifest = new PackageManifest(new Filesystem, getcwd(), $cache);
    $manifest->build();
    if (! in_array(LaravelServiceProvider::class, $manifest->providers(), true)) {
        throw new RuntimeException('Laravel did not discover the HTTP package provider.');
    }

    $app = new Application(getcwd());
    Facade::setFacadeApplication($app);
    $app->register(LaravelServiceProvider::class);
    Http::fakeSequence()->pushStatus(503)->push(['ok' => true]);
    $factory = $app->make(Factory::class);
    if (Http::getFacadeRoot() !== $factory || ! $factory->retry(2)->get('https://api.test')['ok']
        || $factory->recorded()->count() !== 2 || class_exists('PHPUnit\\Framework\\Assert')) {
        throw new RuntimeException('Unexpected production container, autoload or Fake behavior.');
    }

    echo 'Discovery and production smoke passed: Laravel '.Application::VERSION.PHP_EOL;
} finally {
    unlink($cache);
}
