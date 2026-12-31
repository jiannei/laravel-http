<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

/** @mixin PendingRequest */
class Pool extends RequestScheduler
{
    /**
     * @internal
     *
     * @param  int|null  $concurrency
     * @return array<array-key, Response|\Throwable>
     */
    public function wait($concurrency = 0)
    {
        if ($concurrency === null) {
            // Start every transfer before waiting in definition order, propagating rejected chains.
            $promises = iterator_to_array($this->promises());

            return array_map(static function ($promise) {
                return $promise->wait();
            }, $promises);
        }

        return $this->schedule($concurrency);
    }
}
