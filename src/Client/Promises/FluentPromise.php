<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client\Promises;

use GuzzleHttp\Promise\PromiseInterface;

class FluentPromise extends PromiseAdapter
{
    /** @var PromiseInterface */
    protected $guzzlePromise;

    public function __construct(PromiseInterface $guzzlePromise)
    {
        $this->guzzlePromise = $guzzlePromise;
    }

    public function getGuzzlePromise(): PromiseInterface
    {
        return $this->guzzlePromise;
    }

    public function otherwise(callable $onRejected): PromiseInterface
    {
        return $this->forward('otherwise', [$onRejected]);
    }

    public function getState(): string
    {
        return $this->guzzlePromise->getState();
    }

    /** @return mixed */
    public function wait($unwrap = true)
    {
        return $this->guzzlePromise->wait($unwrap);
    }

    protected function forward($method, array $parameters)
    {
        $result = $this->guzzlePromise->{$method}(...$parameters);

        if (! $result instanceof PromiseInterface) {
            return $result;
        }

        $this->guzzlePromise = $result;

        return $this;
    }

    public function __call($method, $parameters)
    {
        return $this->forward($method, $parameters);
    }
}
