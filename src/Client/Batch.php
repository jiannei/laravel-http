<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use LogicException;
use Throwable;

/** @mixin PendingRequest */
class Batch extends RequestScheduler
{
    /** @var int */
    public $totalRequests = 0;

    /** @var int */
    public $pendingRequests = 0;

    /** @var int */
    public $failedRequests = 0;

    /** @var DateTimeImmutable */
    public $createdAt;

    /** @var DateTimeImmutable|null */
    public $finishedAt;

    /** @var bool */
    protected $inProgress = false;

    /** @var int|null */
    protected $concurrencyLimit;

    /** @var Closure|null */
    protected $beforeCallback;

    /** @var Closure|null */
    protected $progressCallback;

    /** @var Closure|null */
    protected $catchCallback;

    /** @var Closure|null */
    protected $thenCallback;

    /** @var Closure|null */
    protected $finallyCallback;

    /** @param  Factory|null  $factory */
    public function __construct($factory = null)
    {
        parent::__construct($factory);

        $this->createdAt = $this->now();
    }

    private function now(): DateTimeImmutable
    {
        return class_exists(CarbonImmutable::class) ? new CarbonImmutable : new DateTimeImmutable;
    }

    /**
     * @param  string|null  $key
     * @return PendingRequest
     */
    protected function addRequest($key = null)
    {
        if ($this->inProgress) {
            throw new BatchInProgressException;
        }

        $request = parent::addRequest($key);
        $this->totalRequests = $this->pendingRequests = count($this->requests);

        return $request;
    }

    /** @param  Closure(Batch): void  $callback */
    public function before(Closure $callback): self
    {
        $this->beforeCallback = $callback;

        return $this;
    }

    /** @param  Closure(Batch, int|string, Response): void  $callback */
    public function progress(Closure $callback): self
    {
        $this->progressCallback = $callback;

        return $this;
    }

    /** @param  Closure(Batch, int|string, Response|Throwable): void  $callback */
    public function catch(Closure $callback): self
    {
        $this->catchCallback = $callback;

        return $this;
    }

    /** @param  Closure(Batch, array<array-key, Response>): void  $callback */
    public function then(Closure $callback): self
    {
        $this->thenCallback = $callback;

        return $this;
    }

    /** @param  Closure(Batch, array<array-key, Response|Throwable>): void  $callback */
    public function finally(Closure $callback): self
    {
        $this->finallyCallback = $callback;

        return $this;
    }

    public function concurrency(int $limit): self
    {
        $this->concurrencyLimit = $limit;

        return $this;
    }

    public function defer(): DeferredCallback
    {
        if (! function_exists('Illuminate\\Support\\defer') || ! class_exists(DeferredCallback::class)
            || ! function_exists('app') || ! app() instanceof Container
            || ! app()->bound(DeferredCallbackCollection::class)) {
            throw new LogicException('Deferring HTTP batches requires Laravel deferred callback support.');
        }

        return \Illuminate\Support\defer(function () {
            return $this->send();
        });
    }

    /** @return array<array-key, Response|Throwable> */
    public function send(): array
    {
        if ($this->inProgress) {
            throw new BatchInProgressException;
        }

        $this->inProgress = true;
        $this->pendingRequests = $this->totalRequests;
        $this->failedRequests = 0;
        $this->finishedAt = null;

        try {
            if ($this->beforeCallback !== null) {
                ($this->beforeCallback)($this);
            }

            $results = $this->schedule($this->concurrencyLimit, function ($key, $result) {
                $this->pendingRequests--;

                if ($result instanceof Response && $result->successful()) {
                    if ($this->progressCallback !== null) {
                        ($this->progressCallback)($this, $key, $result);
                    }
                } elseif (($result instanceof Response && $result->failed()) || $result instanceof RequestException
                    || $result instanceof GuzzleRequestException || $result instanceof ConnectionException) {
                    $this->failedRequests++;

                    if ($this->catchCallback !== null) {
                        ($this->catchCallback)($this, $key, $result);
                    }
                }
            });

            if (! $this->hasFailures() && $this->thenCallback !== null) {
                ($this->thenCallback)($this, $results);
            }

            if ($this->finallyCallback !== null) {
                ($this->finallyCallback)($this, $results);
            }

            $this->finishedAt = $this->now();

            return $results;
        } finally {
            $this->inProgress = false;
        }
    }

    public function processedRequests(): int
    {
        return $this->totalRequests - $this->pendingRequests;
    }

    public function finished(): bool
    {
        return $this->finishedAt !== null;
    }

    public function hasFailures(): bool
    {
        return $this->failedRequests > 0;
    }
}
