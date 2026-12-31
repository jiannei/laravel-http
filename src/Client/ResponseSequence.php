<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Jiannei\LaravelHttp\Support\Traits\Macroable;
use OutOfBoundsException;
use Psr\Http\Message\StreamInterface;

class ResponseSequence
{
    use Macroable;

    /**
     * The responses in the sequence.
     *
     * @var array<mixed>
     */
    protected $responses;

    /**
     * Indicates that invoking this sequence when it is empty should throw an exception.
     *
     * @var bool
     */
    protected $failWhenEmpty = true;

    /**
     * The response that should be returned when the sequence is empty.
     *
     * @var PromiseInterface|Closure|null
     */
    protected $emptyResponse;

    /**
     * @param  array<mixed>  $responses
     */
    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    /**
     * Push a response to the sequence.
     *
     * @param  StreamInterface|array<mixed>|string|resource|null  $body
     * @param  array<string, string|string[]>  $headers
     * @return $this
     */
    public function push($body = null, int $status = 200, array $headers = [])
    {
        return $this->pushResponse(Factory::response($body, $status, $headers));
    }

    /**
     * Push a response with the given status code to the sequence.
     *
     * @param  array<string, string|string[]>  $headers
     * @return $this
     */
    public function pushStatus(int $status, array $headers = [])
    {
        return $this->push('', $status, $headers);
    }

    /**
     * Push response with the contents of a file as the body to the sequence.
     *
     * @param  array<string, string|string[]>  $headers
     * @return $this
     */
    public function pushFile(string $filePath, int $status = 200, array $headers = [])
    {
        $body = file_get_contents($filePath);
        if ($body === false) {
            throw new \RuntimeException('Unable to read response fixture: '.$filePath);
        }

        return $this->push($body, $status, $headers);
    }

    /**
     * @param  string|null  $message
     * @return $this
     */
    public function pushFailedConnection($message = null)
    {
        return $this->pushResponse(Factory::failedConnection($message));
    }

    /**
     * Push a response to the sequence.
     *
     * @param  mixed  $response
     * @return $this
     */
    public function pushResponse($response)
    {
        $this->responses[] = $response;

        return $this;
    }

    /**
     * Make the sequence return a default response when it is empty.
     *
     * @param  PromiseInterface|Closure  $response
     * @return $this
     */
    public function whenEmpty($response)
    {
        $this->failWhenEmpty = false;
        $this->emptyResponse = $response;

        return $this;
    }

    /**
     * Make the sequence return a default response when it is empty.
     *
     * @return $this
     */
    public function dontFailWhenEmpty()
    {
        return $this->whenEmpty(Factory::response());
    }

    /**
     * Indicate that this sequence has depleted all of its responses.
     *
     * @return bool
     */
    public function isEmpty()
    {
        return count($this->responses) === 0;
    }

    /**
     * Get the next response in the sequence.
     *
     * @param  Request  $request
     * @return mixed
     *
     * @throws OutOfBoundsException
     */
    public function __invoke($request)
    {
        if (! $this->isEmpty()) {
            $response = array_shift($this->responses);

            return $response instanceof Closure ? $response($request) : $response;
        }

        if ($this->failWhenEmpty) {
            throw new OutOfBoundsException('A request was made, but the response sequence is empty.');
        }

        $response = $this->emptyResponse ?? Factory::response();

        return $response instanceof Closure ? $response() : $response;
    }
}
