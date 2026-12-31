<?php

namespace Jiannei\LaravelHttp\Client\Promises;

use GuzzleHttp\Promise\PromiseInterface;

/** @internal Promises 1.x on PHP 7.0 and 7.1. */
abstract class LegacyPromiseAdapter
{
    abstract protected function forward($method, array $parameters);

    public function then(callable $onFulfilled = null, callable $onRejected = null): PromiseInterface
    {
        return $this->forward('then', [$onFulfilled, $onRejected]);
    }

    public function resolve($value = null)
    {
        $this->forward('resolve', [$value]);
    }

    public function reject($reason)
    {
        $this->forward('reject', [$reason]);
    }

    public function cancel()
    {
        $this->forward('cancel', []);
    }
}
