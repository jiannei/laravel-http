<?php

namespace Jiannei\LaravelHttp\Tests;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Providers\LaravelServiceProvider;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

abstract class TestCase extends PHPUnitTestCase
{
    // Keep one application per example without version-specific PHPUnit lifecycle signatures.
    protected function withApplication(callable $test)
    {
        $previous = Facade::getFacadeApplication();
        $app = new Container;
        (new LaravelServiceProvider($app))->register();
        Facade::clearResolvedInstance(Factory::class);
        Facade::setFacadeApplication($app);

        try {
            $test($app);
        } finally {
            Facade::clearResolvedInstance(Factory::class);
            Facade::setFacadeApplication($previous);
        }
    }
}
