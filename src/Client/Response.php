<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use ArrayAccess;
use Closure;
use GuzzleHttp\Cookie\CookieJarInterface;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\Support\HigherOrderTapProxy;
use InvalidArgumentException;
use Jiannei\LaravelHttp\Support\Traits\Macroable;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * @implements ArrayAccess<array-key, mixed>
 *
 * @mixin ResponseInterface
 */
class Response implements ArrayAccess
{
    use Concerns\DeterminesStatusCode;
    use Macroable {
        __call as macroCall;
    }

    /**
     * The underlying PSR response.
     *
     * @var ResponseInterface
     */
    protected $response;

    /**
     * The decoded JSON response.
     *
     * @var mixed
     */
    protected $decoded;

    /** @var int|null Null until the first decode, even when the decoded value is null. */
    protected $decodingFlags;

    /** @var int */
    public static $defaultJsonDecodingFlags = 0;

    /** @var int|false|null */
    protected $truncateExceptionsAt;

    /** @var CookieJarInterface|null */
    public $cookies;

    /** @var TransferStats|null */
    public $transferStats;

    /**
     * Create a new response instance.
     *
     * @param  ResponseInterface  $response
     * @return void
     */
    public function __construct($response)
    {
        $this->response = $response;
    }

    /**
     * Get the body of the response.
     *
     * @return string
     */
    public function body()
    {
        return (string) $this->response->getBody();
    }

    /**
     * Get the decoded JSON body or a value at the given path.
     *
     * @param  string|array<array-key, array-key|null>|null  $key
     * @param  mixed  $default
     * @param  int|null  $flags
     * @return mixed
     */
    public function json($key = null, $default = null, $flags = null)
    {
        $flags = $flags ?? self::$defaultJsonDecodingFlags;

        if ($this->decodingFlags !== $flags) {
            $this->decoded = json_decode($this->body(), true, 512, $flags);
            $this->decodingFlags = $flags;
        }

        return self::dataGet($this->decoded, $key, $default);
    }

    /**
     * Resolve paths on JSON data without relying on the host's version of data_get().
     *
     * @param  mixed  $target
     * @param  string|array<array-key, array-key|null>|null  $key
     * @param  mixed  $default
     * @return mixed
     */
    private static function dataGet($target, $key, $default = null)
    {
        if ($key === null) {
            return $target;
        }

        $segments = is_array($key) ? $key : explode('.', $key);

        foreach ($segments as $index => $segment) {
            unset($segments[$index]);

            if ($segment === null) {
                return $target;
            }

            if ($segment === '*') {
                if (! is_array($target)) {
                    return value($default);
                }

                // A missing key inside a wildcard contributes null, not the outer default.
                $result = [];
                foreach ($target as $item) {
                    $result[] = self::dataGet($item, $segments);
                }

                return in_array('*', $segments, true)
                    ? array_merge([], ...array_filter($result, 'is_array'))
                    : $result;
            }

            if ($segment === '{first}' || $segment === '{last}') {
                if (! is_array($target) && ! is_object($target)) {
                    throw new InvalidArgumentException('Items cannot be represented by a scalar value.');
                }

                $segment = key(array_slice((array) $target, $segment === '{first}' ? 0 : -1, 1, true));
            } elseif (in_array($segment, ['\\*', '\\{first}', '\\{last}'], true)) {
                $segment = substr($segment, 1);
            }

            if (is_array($target) && array_key_exists((string) $segment, $target)) {
                $target = $target[$segment];
            } elseif (is_object($target) && isset($target->{$segment})) {
                $target = $target->{$segment};
            } else {
                return value($default);
            }
        }

        return $target;
    }

    /**
     * @param  int|null  $flags
     * @return mixed
     */
    public function object($flags = null)
    {
        return json_decode($this->body(), false, 512, $flags ?? self::$defaultJsonDecodingFlags);
    }

    /**
     * @param  string|null  $key
     * @param  int|null  $flags
     * @return Collection<array-key, mixed>
     */
    public function collect($key = null, $flags = null)
    {
        return new Collection((array) $this->json($key, null, $flags));
    }

    /**
     * @param  string|null  $key
     * @param  int|null  $flags
     * @return Fluent
     */
    public function fluent($key = null, $flags = null)
    {
        return new Fluent((array) $this->json($key, null, $flags));
    }

    /** @return resource */
    public function resource()
    {
        return StreamWrapper::getResource($this->response->getBody());
    }

    /**
     * Get a header from the response.
     *
     * @return string
     */
    public function header(string $header)
    {
        return $this->response->getHeaderLine($header);
    }

    /**
     * Get the headers from the response.
     *
     * @return array<string, string[]>
     */
    public function headers()
    {
        return $this->response->getHeaders();
    }

    /**
     * Get the status code of the response.
     *
     * @return int
     */
    public function status()
    {
        return (int) $this->response->getStatusCode();
    }

    /** @return string */
    public function reason()
    {
        return $this->response->getReasonPhrase();
    }

    /**
     * Get the effective URI of the response.
     *
     * @return UriInterface|null
     */
    public function effectiveUri()
    {
        return $this->transferStats === null ? null : $this->transferStats->getEffectiveUri();
    }

    /**
     * Determine if the request was successful.
     *
     * @return bool
     */
    public function successful()
    {
        return $this->status() >= 200 && $this->status() < 300;
    }

    /**
     * Determine if the response was a redirect.
     *
     * @return bool
     */
    public function redirect()
    {
        return $this->status() >= 300 && $this->status() < 400;
    }

    /**
     * Determine if the response indicates a client or server error occurred.
     *
     * @return bool
     */
    public function failed()
    {
        return $this->serverError() || $this->clientError();
    }

    /**
     * Determine if the response indicates a client error occurred.
     *
     * @return bool
     */
    public function clientError()
    {
        return $this->status() >= 400 && $this->status() < 500;
    }

    /**
     * Determine if the response indicates a server error occurred.
     *
     * @return bool
     */
    public function serverError()
    {
        return $this->status() >= 500;
    }

    /** @return $this */
    public function onError(callable $callback)
    {
        if ($this->failed()) {
            $callback($this);
        }

        return $this;
    }

    /**
     * @param  callable|null  $callback
     * @return ($callback is null ? object : $this)
     */
    public function tap($callback = null)
    {
        if ($callback !== null) {
            $callback($this);

            return $this;
        }

        if (class_exists(HigherOrderTapProxy::class)) {
            return new HigherOrderTapProxy($this);
        }

        // Early versions of Illuminate Support have no higher-order tap proxy.
        return new class($this) {
            /** @var Response */
            public $target;

            public function __construct(Response $target)
            {
                $this->target = $target;
            }

            /**
             * @param  array<array-key, mixed>  $parameters
             * @return Response
             */
            public function __call(string $method, array $parameters)
            {
                $this->target->{$method}(...$parameters);

                return $this->target;
            }
        };
    }

    /**
     * Get the response cookies.
     *
     * @return CookieJarInterface|null
     */
    public function cookies()
    {
        return $this->cookies;
    }

    /** @return array<array-key, mixed> */
    public function handlerStats()
    {
        return $this->transferStats === null ? [] : $this->transferStats->getHandlerStats();
    }

    /** @return $this */
    public function close()
    {
        $this->response->getBody()->close();

        return $this;
    }

    /**
     * Get the underlying PSR response for the response.
     *
     * @return ResponseInterface
     */
    public function toPsrResponse()
    {
        return $this->response;
    }

    /** @return RequestException|null */
    public function toException()
    {
        return $this->failed() ? new RequestException($this, $this->truncateExceptionsAt) : null;
    }

    /**
     * @param  null|(callable(Response, RequestException): mixed)  $callback
     * @return $this
     *
     * @throws RequestException
     */
    public function throw($callback = null)
    {
        $exception = $this->toException();

        if ($exception !== null) {
            if (is_callable($callback)) {
                $callback($this, $exception);
            }

            throw $exception;
        }

        return $this;
    }

    /**
     * @param  Closure|bool  $condition
     * @param  callable|null  $callback
     * @return $this
     *
     * @throws RequestException
     */
    public function throwIf($condition, $callback = null)
    {
        $condition = $condition instanceof Closure ? $condition($this) : $condition;

        return $condition ? $this->throw($callback) : $this;
    }

    /**
     * @param  Closure|bool  $condition
     * @return $this
     *
     * @throws RequestException
     */
    public function throwUnless($condition)
    {
        $condition = $condition instanceof Closure ? $condition($this) : $condition;

        return $condition ? $this : $this->throw();
    }

    /**
     * @param  int|callable  $statusCode
     * @return bool
     */
    private function matchesStatus($statusCode)
    {
        return is_callable($statusCode)
            ? (bool) $statusCode($this->status(), $this)
            : $this->status() === $statusCode;
    }

    /**
     * @param  int|callable  $statusCode
     * @return $this
     *
     * @throws RequestException
     */
    public function throwIfStatus($statusCode)
    {
        if ($this->matchesStatus($statusCode)) {
            throw new RequestException($this, $this->truncateExceptionsAt);
        }

        return $this;
    }

    /**
     * @param  int|callable  $statusCode
     * @return $this
     *
     * @throws RequestException
     */
    public function throwUnlessStatus($statusCode)
    {
        if (! $this->matchesStatus($statusCode)) {
            throw new RequestException($this, $this->truncateExceptionsAt);
        }

        return $this;
    }

    /**
     * @return $this
     *
     * @throws RequestException
     */
    public function throwIfClientError()
    {
        return $this->clientError() ? $this->throw() : $this;
    }

    /**
     * @return $this
     *
     * @throws RequestException
     */
    public function throwIfServerError()
    {
        return $this->serverError() ? $this->throw() : $this;
    }

    /** @return $this */
    public function truncateExceptionsAt(int $length)
    {
        $this->truncateExceptionsAt = $length;

        return $this;
    }

    /** @return $this */
    public function dontTruncateExceptions()
    {
        $this->truncateExceptionsAt = false;

        return $this;
    }

    /**
     * @param  string|null  $key
     * @return $this
     */
    public function dump($key = null)
    {
        $content = $this->body();
        $json = json_decode($content);

        if (json_last_error() === JSON_ERROR_NONE) {
            $content = $json;
        }

        if ($this->transferStats !== null) {
            $request = $this->transferStats->getRequest();
            self::dumpValue('"'.$request->getMethod().' '.$request->getUri().'" '.$this->status());
        }

        self::dumpValue(self::dataGet($content, $key));

        return $this;
    }

    /**
     * @param  string|null  $key
     * @return never
     */
    public function dd($key = null)
    {
        $this->dump($key);

        exit(1);
    }

    /** @return $this */
    public function dumpHeaders()
    {
        self::dumpValue($this->headers());

        return $this;
    }

    /** @return never */
    public function ddHeaders()
    {
        $this->dumpHeaders();

        exit(1);
    }

    /**
     * @param  mixed  $value
     * @return void
     */
    private static function dumpValue($value)
    {
        if (function_exists('dump')) {
            dump($value);
        } else {
            var_dump($value);
        }
    }

    /**
     * Determine if the given offset exists.
     *
     * @param  array-key  $offset
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function offsetExists($offset)
    {
        return isset($this->json()[$offset]);
    }

    /**
     * Get the value for a given offset.
     *
     * @param  array-key  $offset
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->json()[$offset];
    }

    /**
     * Set the value at the given offset.
     *
     * @param  array-key|null  $offset
     * @param  mixed  $value
     * @return void
     *
     * @throws LogicException
     */
    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $value)
    {
        throw new LogicException('Response data may not be mutated using array access.');
    }

    /**
     * Unset the value at the given offset.
     *
     * @param  array-key  $offset
     * @return void
     *
     * @throws LogicException
     */
    #[\ReturnTypeWillChange]
    public function offsetUnset($offset)
    {
        throw new LogicException('Response data may not be mutated using array access.');
    }

    /**
     * Get the body of the response.
     *
     * @return string
     */
    public function __toString()
    {
        return $this->body();
    }

    /**
     * Dynamically proxy other methods to the underlying response.
     *
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        return static::hasMacro($method)
            ? $this->macroCall($method, $parameters)
            : $this->response->{$method}(...$parameters);
    }

    /** @return void */
    public static function flushState()
    {
        self::$defaultJsonDecodingFlags = 0;
    }
}
