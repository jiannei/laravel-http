<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Support;

use Closure;
use Throwable;

/** @internal One schedule per send; asynchronous attempts use Guzzle's delay option. */
final class Retry
{
    /** @var int|array<int, int> */
    private $times;

    /** @var int|Closure */
    private $sleepMilliseconds;

    public function __construct($times, $sleepMilliseconds)
    {
        $this->times = $times;
        $this->sleepMilliseconds = $sleepMilliseconds;
    }

    public function attempts(): int
    {
        return is_array($this->times) ? count($this->times) + 1 : $this->times;
    }

    /** @return int|float */
    public function delay(int $attempt, $exception)
    {
        if (is_array($this->times)) {
            return $this->times[$attempt - 1] ?? 0;
        }

        return $this->sleepMilliseconds instanceof Closure
            ? ($this->sleepMilliseconds)($attempt, $exception)
            : $this->sleepMilliseconds;
    }

    /**
     * @template T
     *
     * @param  callable(int): T  $callback
     * @param  callable(Throwable): bool  $when
     * @return T
     */
    public function run(callable $callback, callable $when)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback($attempt);
            } catch (Throwable $e) {
                if ($attempt >= $this->attempts() || ! $when($e)) {
                    throw $e;
                }

                $delay = $this->delay($attempt, $e);
                if ($delay > 0) {
                    usleep((int) ($delay * 1000));
                }
            }
        }
    }
}
