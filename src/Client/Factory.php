<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;
use InvalidArgumentException;
use Jiannei\LaravelHttp\Support\Traits\Macroable;
use JsonException;
use LogicException;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\StreamInterface;

/** @mixin PendingRequest */
class Factory
{
    use Macroable {
        __call as macroCall;
    }

    /** @var Dispatcher|null */
    protected $dispatcher;

    /** @var callable[] */
    protected $globalMiddleware = [];

    /** @var Closure|array<string, mixed> */
    protected $globalOptions = [];

    /** @var callable[] */
    protected $stubCallbacks = [];

    /** @var bool */
    protected $recording = false;

    /** @var array<int, array{Request, Response|null}> */
    protected $recorded = [];

    /** @var ResponseSequence[] */
    protected $responseSequences = [];

    /** @var bool */
    protected $preventStrayRequests = false;

    /** @var string[] */
    protected $allowedStrayRequestUrls = [];

    /** @param  Dispatcher|null  $dispatcher */
    public function __construct($dispatcher = null)
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * @param  callable  $middleware
     * @return $this
     */
    public function globalMiddleware($middleware)
    {
        $this->globalMiddleware[] = $middleware;

        return $this;
    }

    /**
     * @param  callable  $middleware
     * @return $this
     */
    public function globalRequestMiddleware($middleware)
    {
        return $this->globalMiddleware(Middleware::mapRequest($middleware));
    }

    /**
     * @param  callable  $middleware
     * @return $this
     */
    public function globalResponseMiddleware($middleware)
    {
        return $this->globalMiddleware(Middleware::mapResponse($middleware));
    }

    /**
     * @param  Closure|array<string, mixed>  $options
     * @return $this
     */
    public function globalOptions($options)
    {
        $this->globalOptions = $options;

        return $this;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withoutGlobalConfiguration(Closure $callback)
    {
        $middleware = $this->globalMiddleware;
        $options = $this->globalOptions;
        $this->globalMiddleware = [];
        $this->globalOptions = [];

        try {
            return $callback();
        } finally {
            $this->globalMiddleware = $middleware;
            $this->globalOptions = $options;
        }
    }

    /**
     * @param  StreamInterface|array<mixed>|string|resource|null  $body
     * @param  int  $status
     * @param  array<string, mixed>  $headers
     * @return PromiseInterface
     */
    public static function response($body = null, $status = 200, $headers = [])
    {
        return Create::promiseFor(static::psr7Response($body, $status, $headers));
    }

    /**
     * @param  StreamInterface|array<mixed>|string|resource|null  $body
     * @param  int  $status
     * @param  array<string, mixed>  $headers
     * @return Psr7Response
     */
    public static function psr7Response($body = null, $status = 200, $headers = [])
    {
        if (is_array($body)) {
            try {
                $body = json_encode($body, PHP_VERSION_ID >= 70300 ? JSON_THROW_ON_ERROR : 0);
            } catch (JsonException $e) {
                throw new InvalidArgumentException('HTTP fake response body could not be JSON encoded.', 0, $e);
            }

            if ($body === false) {
                throw new InvalidArgumentException('HTTP fake response body could not be JSON encoded.');
            }

            $headers['Content-Type'] = 'application/json';
        }

        if ($body !== null && ! is_string($body) && ! $body instanceof StreamInterface
            && (! is_resource($body) || get_resource_type($body) !== 'stream')) {
            throw new InvalidArgumentException('HTTP fake response body must be a string, array, stream resource, Psr\Http\Message\StreamInterface, or null.');
        }

        return new Psr7Response($status, static::normalizeResponseHeaders($headers), $body);
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, string[]>
     */
    protected static function normalizeResponseHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            $values = is_array($value) ? $value : [$value];
            $headers[$name] = [];

            foreach ($values ?: [''] as $item) {
                if (is_float($item) && ! is_finite($item)) {
                    // Avoid non-finite float conversion warnings on PHP 8.5+.
                    $headers[$name][] = is_nan($item) ? 'NAN' : ($item > 0 ? 'INF' : '-INF');
                } elseif ($item === null || is_scalar($item) || $item instanceof Stringable) {
                    $headers[$name][] = (string) $item;
                } else {
                    throw new InvalidArgumentException('HTTP fake response header values must be scalar, null, Laravel Stringable, or arrays of scalar, null, or Laravel Stringable values.');
                }
            }
        }

        return $headers;
    }

    /**
     * @param  StreamInterface|array<mixed>|string|resource|null  $body
     * @param  int  $status
     * @param  array<string, mixed>  $headers
     * @return RequestException
     */
    public static function failedRequest($body = null, $status = 200, $headers = [])
    {
        return new RequestException(new Response(static::psr7Response($body, $status, $headers)));
    }

    /**
     * @param  string|null  $message
     * @return Closure(Request): PromiseInterface
     */
    public static function failedConnection($message = null)
    {
        return static function (Request $request) use ($message) {
            $psrRequest = $request->toPsrRequest();
            $uri = $psrRequest->getUri();

            return Create::rejectionFor(new ConnectException(
                $message ?? "cURL error 6: Could not resolve host: {$uri->getHost()} (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for {$uri}.",
                $psrRequest
            ));
        };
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
        $this->recorded = [];

        if (is_array($callback) && ! is_callable($callback)) {
            foreach ($callback as $url => $response) {
                $this->stubUrl((string) $url, $response);
            }

            return $this;
        }

        $this->stubCallbacks[] = static function (Request $request, array $options) use ($callback) {
            $response = is_callable($callback) ? $callback($request, $options) : ($callback ?? static::response());

            // Resolve nested fakes, but keep callable-looking strings and arrays as response data.
            while (is_object($response) && is_callable($response) && ! $response instanceof PromiseInterface) {
                $response = $response($request, $options);
            }

            return $response;
        };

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
     * @param  Response|\Psr\Http\Message\ResponseInterface|PromiseInterface|callable|int|string|array<mixed>|null|false  $callback
     * @return $this
     */
    public function stubUrl($url, $callback)
    {
        $pattern = '*'.ltrim($url, '*');

        return $this->fake(static function (Request $request) use ($pattern, $callback) {
            if (! Str::is($pattern, $request->url())) {
                return null;
            }

            if (is_int($callback)) {
                if ($callback < 100 || $callback > 599) {
                    throw new InvalidArgumentException('HTTP status code must be between 100 and 599.');
                }

                return static::response(null, $callback);
            }

            // An explicit empty array is a JSON response, not a reason to fall through to the network.
            return is_string($callback) || $callback === [] ? static::response($callback) : $callback;
        });
    }

    /**
     * @param  bool  $prevent
     * @return $this
     */
    public function preventStrayRequests($prevent = true)
    {
        $this->preventStrayRequests = $prevent;

        return $this;
    }

    /** @return bool */
    public function preventingStrayRequests()
    {
        return $this->preventStrayRequests;
    }

    /**
     * @param  string[]|null  $only
     * @return $this
     */
    public function allowStrayRequests($only = null)
    {
        if ($only === null) {
            $this->preventStrayRequests(false);
            $this->allowedStrayRequestUrls = [];
        } else {
            $this->allowedStrayRequestUrls = array_values($only);
        }

        return $this;
    }

    /** @return $this */
    public function record()
    {
        $this->recording = true;

        return $this;
    }

    /**
     * @param  Request  $request
     * @param  Response|null  $response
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
        foreach ([Assert::class, 'PHPUnit_Framework_Assert'] as $assert) {
            if (class_exists($assert)) {
                return $assert;
            }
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
     * @param  list<string|callable>  $callbacks
     * @return void
     */
    public function assertSentInOrder($callbacks)
    {
        $this->assertSentCount(count($callbacks));
        $assert = $this->assertions();

        foreach ($callbacks as $index => $callback) {
            list($request, $response) = $this->recorded[$index];
            $matches = is_callable($callback) ? $callback($request, $response) : $request->url() === $callback;

            $assert::assertTrue($matches, 'An expected request (#'.($index + 1).') was not recorded.');
        }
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
     * @return Collection<int, array{Request, Response|null}>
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

    /** @return PendingRequest */
    public function createPendingRequest()
    {
        return $this->newPendingRequest()
            ->stub($this->stubCallbacks)
            ->preventStrayRequests($this->preventStrayRequests)
            ->allowStrayRequests($this->allowedStrayRequestUrls);
    }

    /** @return PendingRequest */
    protected function newPendingRequest()
    {
        $options = $this->globalOptions;

        return (new PendingRequest($this, $this->globalMiddleware))
            ->withOptions($options instanceof Closure ? $options() : $options);
    }

    /** @return Dispatcher|null */
    public function getDispatcher()
    {
        return $this->dispatcher;
    }

    /** @return callable[] */
    public function getGlobalMiddleware()
    {
        return $this->globalMiddleware;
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

        return $this->createPendingRequest()->{$method}(...$parameters);
    }
}
