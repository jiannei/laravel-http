<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v7.30.7 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Jiannei\LaravelHttp\Support\Traits\Macroable;
use LogicException;
use PHPUnit\Framework\Assert;

/** @mixin PendingRequest */
class Factory
{
    use Macroable {
        __call as macroCall;
    }

    /** @var callable[] */
    protected $stubCallbacks;

    /** @var bool */
    protected $recording = false;

    /** @var array<int, array{Request, Response}> */
    protected $recorded = [];

    /** @var ResponseSequence[] */
    protected $responseSequences = [];

    public function __construct()
    {
        $this->stubCallbacks = [];
    }

    /**
     * @param  array<mixed>|string|null  $body
     * @param  int  $status
     * @param  array<string, string|string[]>  $headers
     * @return PromiseInterface
     */
    public static function response($body = null, $status = 200, $headers = [])
    {
        if (is_array($body)) {
            $body = json_encode($body);
            if ($body === false) {
                throw new \InvalidArgumentException(json_last_error_msg());
            }
            $headers['Content-Type'] = 'application/json';
        }

        return Create::promiseFor(new Psr7Response($status, $headers, $body));
    }

    /**
     * @param  array<mixed>  $responses
     * @return ResponseSequence
     */
    public function sequence(array $responses = [])
    {
        return $this->responseSequences[] = new ResponseSequence($responses);
    }

    /**
     * @param  callable|array<string, mixed>|PromiseInterface|null  $callback
     * @return $this
     */
    public function fake($callback = null)
    {
        $this->record();

        if (is_array($callback) && ! is_callable($callback)) {
            foreach ($callback as $url => $response) {
                $this->stubUrl($url, $response);
            }
        } elseif (is_callable($callback)) {
            $this->stubCallbacks[] = $callback;
        } else {
            $this->stubCallbacks[] = function () use ($callback) {
                return $callback ?? static::response();
            };
        }

        return $this;
    }

    /**
     * @param  string  $url
     * @return ResponseSequence
     */
    public function fakeSequence($url = '*')
    {
        $sequence = $this->sequence();
        $this->stubUrl($url, $sequence);

        return $sequence;
    }

    /**
     * @param  string  $url
     * @param  mixed  $callback
     * @return $this
     */
    public function stubUrl($url, $callback)
    {
        $pattern = '*'.ltrim($url, '*');

        return $this->fake(function (Request $request, array $options) use ($pattern, $callback) {
            if (! Str::is($pattern, $request->url())) {
                return null;
            }

            return is_callable($callback) ? $callback($request, $options) : $callback;
        });
    }

    /** @return $this */
    protected function record()
    {
        $this->recording = true;

        return $this;
    }

    /**
     * @param  Request  $request
     * @param  Response  $response
     * @return void
     */
    public function recordRequestResponsePair($request, $response)
    {
        if ($this->recording) {
            $this->recorded[] = [$request, $response];
        }
    }

    /**
     * Resolve PHPUnit only for assertions, never when sending or faking requests.
     *
     * @return class-string
     */
    private function assertions()
    {
        if (class_exists(Assert::class)) {
            return Assert::class;
        }

        if (class_exists('PHPUnit_Framework_Assert')) {
            return 'PHPUnit_Framework_Assert';
        }

        throw new LogicException('Install phpunit/phpunit to use HTTP client assertions.');
    }

    /**
     * @param  callable  $callback
     * @return void
     */
    public function assertSent($callback)
    {
        $assert = $this->assertions();
        $assert::assertTrue($this->recorded($callback)->count() > 0, 'An expected request was not recorded.');
    }

    /**
     * @param  callable  $callback
     * @return void
     */
    public function assertNotSent($callback)
    {
        $assert = $this->assertions();
        $assert::assertFalse($this->recorded($callback)->count() > 0, 'Unexpected request was recorded.');
    }

    /** @return void */
    public function assertNothingSent()
    {
        $assert = $this->assertions();
        $assert::assertEmpty($this->recorded, 'Requests were recorded.');
    }

    /**
     * @param  int  $count
     * @return void
     */
    public function assertSentCount($count)
    {
        $assert = $this->assertions();
        $assert::assertCount($count, $this->recorded);
    }

    /** @return void */
    public function assertSequencesAreEmpty()
    {
        $assert = $this->assertions();
        foreach ($this->responseSequences as $sequence) {
            $assert::assertTrue($sequence->isEmpty(), 'Not all response sequences are empty.');
        }
    }

    /**
     * @param  callable|null  $callback
     * @return Collection<int, array{Request, Response}>
     */
    public function recorded($callback = null)
    {
        $records = new Collection($this->recorded);

        if ($callback === null) {
            return $records;
        }

        return $records->filter(function ($pair) use ($callback) {
            return $callback($pair[0], $pair[1]);
        });
    }

    /**
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        $request = (new PendingRequest($this))->stub($this->stubCallbacks);

        return $request->{$method}(...$parameters);
    }
}
