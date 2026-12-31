<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\EachPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Utils;
use InvalidArgumentException;
use Jiannei\LaravelHttp\Client\Promises\FluentPromise;
use Jiannei\LaravelHttp\Client\Promises\LazyPromise;
use Throwable;

/** @internal */
abstract class RequestScheduler
{
    /** @var Factory */
    protected $factory;

    /** @var callable */
    protected $handler;

    /** @var array<array-key, PendingRequest> */
    protected $requests = [];

    /** @param  Factory|null  $factory */
    public function __construct($factory = null)
    {
        $this->factory = $factory ?: new Factory;
        $this->handler = method_exists(Utils::class, 'chooseHandler')
            ? Utils::chooseHandler()
            : \GuzzleHttp\choose_handler();
    }

    /** @return PendingRequest */
    public function as(string $key)
    {
        return $this->addRequest($key);
    }

    /** @return PendingRequest */
    public function newRequest()
    {
        return $this->addRequest();
    }

    /**
     * @param  string|null  $key
     * @return PendingRequest
     */
    protected function addRequest($key = null)
    {
        $request = $this->factory->createPendingRequest()->setHandler($this->handler)->async();

        if ($key === null) {
            return $this->requests[] = $request;
        }

        return $this->requests[$key] = $request;
    }

    /** @return array<array-key, PendingRequest> */
    public function getRequests(): array
    {
        return $this->requests;
    }

    /**
     * @param  int|null  $concurrency
     * @param  (callable(int|string, mixed): void)|null  $onSettled
     * @return array<array-key, Response|Throwable>
     */
    protected function schedule($concurrency, $onSettled = null)
    {
        if ($concurrency < 0) {
            throw new InvalidArgumentException('Concurrency must be non-negative.');
        }

        if (! $this->requests) {
            return [];
        }

        // Batch reserves keys in definition order. A bounded pool returns completion order.
        $results = $onSettled === null ? [] : array_fill_keys(array_keys($this->requests), null);

        // A later build failure can reject the aggregate while earlier settlements are still queued.
        $settled = function ($result, $key, PromiseInterface $aggregate) use (&$results, $onSettled) {
            if ($aggregate->getState() !== PromiseInterface::PENDING) {
                return;
            }

            $results[$key] = $result;

            if ($onSettled !== null) {
                $onSettled($key, $result);
            }
        };

        (new EachPromise($this->promises(), [
            'concurrency' => $concurrency,
            'fulfilled' => $settled,
            'rejected' => function ($reason, $key, PromiseInterface $aggregate) use (&$results, $onSettled) {
                if ($aggregate->getState() !== PromiseInterface::PENDING) {
                    return;
                }

                $exception = Create::exceptionFor($reason);
                if ($onSettled !== null) {
                    // A batch counts a rejected chain but only returns fulfilled values, including HTTP exceptions.
                    unset($results[$key]);
                    $onSettled($key, $exception);
                } else {
                    $results[$key] = $exception;
                }
            },
        ]))->promise()->wait();

        return $results;
    }

    /** @return \Generator */
    protected function promises()
    {
        foreach ($this->requests as $key => $request) {
            // Only start a transfer when EachPromise has a slot for it.
            $promise = $request->getPromise();

            // Do not append EachPromise's bookkeeping to the user's fluent chain.
            if ($promise instanceof LazyPromise || $promise instanceof FluentPromise) {
                $promise = $promise->getGuzzlePromise();
            }

            yield $key => $promise;
        }
    }

    /**
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        return $this->newRequest()->{$method}(...$parameters);
    }
}
