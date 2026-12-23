<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v7.30.7 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Support;

use Exception;

/** @internal */
final class Retry
{
    /**
     * @template T
     *
     * @param  callable(int): T  $callback
     * @return T
     */
    public static function run(int $times, callable $callback, int $sleep)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback($attempt);
            } catch (Exception $e) {
                if ($attempt >= $times) {
                    throw $e;
                }

                if ($sleep > 0) {
                    usleep($sleep * 1000);
                }
            }
        }
    }
}
