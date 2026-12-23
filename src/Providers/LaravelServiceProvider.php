<?php

/*
 * This file is part of jiannei/laravel-http (MIT). See LICENSE.
 */

namespace Jiannei\LaravelHttp\Providers;

use Illuminate\Support\ServiceProvider;
use Jiannei\LaravelHttp\Client\Factory;

class LaravelServiceProvider extends ServiceProvider
{
    /** @return void */
    public function register()
    {
        // The facade and injected clients must share fakes and recorded requests.
        if (! $this->app->bound(Factory::class)) {
            $this->app->singleton(Factory::class, function () {
                return new Factory;
            });
        }
    }
}
