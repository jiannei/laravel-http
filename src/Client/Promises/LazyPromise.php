<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client\Promises;

use Closure;

use GuzzleHttp\Promise\PromiseInterface;
use LogicException;
use RuntimeException;


class LazyPromise extends PromiseAdapter
{
    /** @var Closure|null */
    protected $promiseBuilder;

    /** @var FluentPromise|null */
    protected $guzzlePromise;

    /** @var bool */
    private $building = false;

    /** @var array<int, array{string, array}> */
    protected $pending = [];

    /** @param  Closure(): PromiseInterface  $promiseBuilder */
    public function __construct(Closure $promiseBuilder)
    {
        $this->promiseBuilder = $promiseBuilder;
    }

    public function promiseNeedsBuilt(): bool
    {
        return $this->guzzlePromise === null;
    }

    public function buildPromise(): PromiseInterface
    {
        if (! $this->promiseNeedsBuilt()) {
            throw new RuntimeException('Promise already built');
        }

        if ($this->building) {
            throw new LogicException('Promise is already being built');
        }

        $this->building = true;
        try {
            // A configuration error is not a rejection from a dispatched request.
            $promise = ($this->promiseBuilder)();
            $this->guzzlePromise = $promise instanceof FluentPromise ? $promise : new FluentPromise($promise);
            $this->promiseBuilder = null;
        } finally {
            $this->building = false;
        }

        foreach ($this->pending as $callback) {
            list($method, $parameters) = $callback;
            $this->guzzlePromise->{$method}(...$parameters);
        }

        $this->pending = [];

        return $this->guzzlePromise;
    }

    public function otherwise(callable $onRejected): PromiseInterface
    {
        return $this->forward('otherwise', [$onRejected]);
    }

    public function getState(): string
    {
        return $this->promiseNeedsBuilt() ? PromiseInterface::PENDING : $this->guzzlePromise->getState();
    }

    /** @internal Start or reuse the transfer without changing the user's fluent chain. */
    public function getGuzzlePromise(): PromiseInterface
    {
        $promise = $this->guzzlePromise ?? $this->buildPromise();

        return $promise->getGuzzlePromise();
    }

    /** @return mixed */
    public function wait($unwrap = true)
    {
        return $this->getGuzzlePromise()->wait($unwrap);
    }

    protected function forward($method, array $parameters)
    {
        if ($method !== 'then' && $method !== 'otherwise') {
            throw new LogicException("Cannot {$method} a lazy promise.");
        }

        if ($this->promiseNeedsBuilt()) {
            $this->pending[] = [$method, $parameters];

            return $this;
        }

        return $this->guzzlePromise->{$method}(...$parameters);
    }
}
