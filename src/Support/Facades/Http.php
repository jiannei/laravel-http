<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Support\Facades;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade as IlluminateFacade;
use Jiannei\LaravelHttp\Client\Batch;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\PendingRequest;
use Jiannei\LaravelHttp\Client\Promises\LazyPromise;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\RequestException;
use Jiannei\LaravelHttp\Client\Response;
use Jiannei\LaravelHttp\Client\ResponseSequence;
use JsonSerializable;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;

/**

 * @method static mixed withoutGlobalConfiguration(Closure $callback)
 * @method static PromiseInterface response(StreamInterface|array|string|resource|null $body = null, int $status = 200, array $headers = [])
 * @method static Psr7Response psr7Response(StreamInterface|array|string|resource|null $body = null, int $status = 200, array $headers = [])
 * @method static RequestException failedRequest(StreamInterface|array|string|resource|null $body = null, int $status = 200, array $headers = [])
 * @method static Closure failedConnection(string|null $message = null)
 * @method static ResponseSequence sequence(array $responses = [])
 * @method static bool preventingStrayRequests()

 * @method static void recordRequestResponsePair(Request $request, Response|null $response)
 * @method static void assertSent(callable $callback)
 * @method static void assertSentInOrder(list<string|callable> $callbacks)
 * @method static void assertNotSent(callable $callback)
 * @method static void assertNothingSent()
 * @method static void assertSentCount(int $count)
 * @method static void assertSequencesAreEmpty()
 * @method static Collection<int, array{Request, Response|null}> recorded(callable|null $callback = null)
 * @method static PendingRequest createPendingRequest()
 * @method static Dispatcher|null getDispatcher()
 * @method static callable[] getGlobalMiddleware()
 * @method static void macro(string $name, callable $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool hasMacro(string $name)
 * @method static void flushMacros()
 * @method static mixed macroCall(string $method, array $parameters)
 * @method static PendingRequest baseUrl(string $url)
 * @method static PendingRequest withBody(StreamInterface|string|resource $content, string $contentType = 'application/json')
 * @method static PendingRequest asJson()
 * @method static PendingRequest asForm()
 * @method static PendingRequest attach(string|array $name, string|resource|StreamInterface $contents = '', string|null $filename = null, array $headers = [])
 * @method static PendingRequest asMultipart()
 * @method static PendingRequest bodyFormat(string $format)
 * @method static PendingRequest withQueryParameters(array $parameters)
 * @method static PendingRequest contentType(string $contentType)
 * @method static PendingRequest acceptJson()
 * @method static PendingRequest accept(string $contentType)
 * @method static PendingRequest withHeaders(array $headers)
 * @method static PendingRequest withHeader(string $name, mixed $value)
 * @method static PendingRequest replaceHeaders(array $headers)
 * @method static PendingRequest withBasicAuth(string $username, string $password)
 * @method static PendingRequest withDigestAuth(string $username, string $password)
 * @method static PendingRequest withNtlmAuth(string $username, string $password)
 * @method static PendingRequest withToken(string $token, string $type = 'Bearer')
 * @method static PendingRequest withUserAgent(string|bool $userAgent)
 * @method static PendingRequest withUrlParameters(array $parameters = [])
 * @method static PendingRequest withCookies(array<string, string> $cookies, string $domain)
 * @method static PendingRequest maxRedirects(int $max)
 * @method static PendingRequest withoutRedirecting()
 * @method static PendingRequest withoutVerifying()
 * @method static PendingRequest sink(string|resource|StreamInterface $to)
 * @method static PendingRequest timeout(int|float $seconds)
 * @method static PendingRequest connectTimeout(int|float $seconds)
 * @method static PendingRequest retry(array|int $times, Closure|int $sleepMilliseconds = 0, callable|null $when = null, bool $throw = true)
 * @method static PendingRequest withOptions(array<string, mixed> $options)
 * @method static PendingRequest withMiddleware(callable $middleware)
 * @method static PendingRequest withRequestMiddleware(callable $middleware)
 * @method static PendingRequest withResponseMiddleware(callable $middleware)
 * @method static PendingRequest withAttributes(array $attributes)
 * @method static PendingRequest beforeSending(callable $callback)
 * @method static PendingRequest afterResponse(callable $callback)
 * @method static PendingRequest throw(callable|null $callback = null)
 * @method static PendingRequest throwIf(callable|bool $condition)
 * @method static PendingRequest throwUnless(callable|bool $condition)
 * @method static PendingRequest dump()
 * @method static PendingRequest dd()
 * @method static Response|PromiseInterface get(string $url, array|string|null $query = null)
 * @method static Response|PromiseInterface head(string $url, array|string|null $query = null)
 * @method static Response|PromiseInterface query(string $url, array|JsonSerializable|Arrayable $data = [])
 * @method static Response|PromiseInterface post(string $url, array|JsonSerializable|Arrayable $data = [])
 * @method static Response|PromiseInterface patch(string $url, array|JsonSerializable|Arrayable $data = [])
 * @method static Response|PromiseInterface put(string $url, array|JsonSerializable|Arrayable $data = [])
 * @method static Response|PromiseInterface delete(string $url, array|JsonSerializable|Arrayable $data = [])
 * @method static array pool(callable $callback, int|null $concurrency = 0)
 * @method static Batch batch(callable $callback)
 * @method static Response|LazyPromise send(string $method, string $url, array<string, mixed> $options = [])
 * @method static Client buildClient()
 * @method static Client createClient(HandlerStack $handlerStack)
 * @method static HandlerStack buildHandlerStack()
 * @method static HandlerStack pushHandlers(HandlerStack $handlerStack)
 * @method static Closure buildBeforeSendingHandler()
 * @method static Closure buildRecorderHandler()
 * @method static Closure buildStubHandler()
 * @method static RequestInterface runBeforeSendingCallbacks(RequestInterface $request, array $options)
 * @method static array mergeOptions(array ...$options)
 * @method static PendingRequest stub(callable|array|Collection $callback)
 * @method static bool isAllowedRequestUrl(string $url)
 * @method static PendingRequest async(bool $async = true)
 * @method static PromiseInterface|null getPromise()
 * @method static PendingRequest truncateExceptionsAt(int $length)
 * @method static PendingRequest dontTruncateExceptions()
 * @method static PendingRequest setClient(Client $client)
 * @method static PendingRequest setHandler(callable $handler)
 * @method static array<string, mixed> getOptions()
 * @method static PendingRequest|mixed when(mixed $value = null, callable|null $callback = null, callable|null $default = null)
 * @method static PendingRequest|mixed unless(mixed $value = null, callable|null $callback = null, callable|null $default = null)
 *
 * @see Factory
 * @see PendingRequest
 */
class Http extends IlluminateFacade
{
    /** @return class-string<Factory> */
    protected static function getFacadeAccessor()
    {
        return Factory::class;
    }

    /**
     * @param  callable  $middleware
     * @return Factory
     */
    public static function globalMiddleware($middleware)
    {
        return static::shareFactory(static::configurationFactory()->globalMiddleware($middleware));
    }

    /**
     * @param  callable  $middleware
     * @return Factory
     */
    public static function globalRequestMiddleware($middleware)
    {
        return static::shareFactory(static::configurationFactory()->globalRequestMiddleware($middleware));
    }

    /**
     * @param  callable  $middleware
     * @return Factory
     */
    public static function globalResponseMiddleware($middleware)
    {
        return static::shareFactory(static::configurationFactory()->globalResponseMiddleware($middleware));
    }

    /**
     * @param  Closure|array<string, mixed>  $options
     * @return Factory
     */
    public static function globalOptions($options)
    {
        return static::shareFactory(static::configurationFactory()->globalOptions($options));
    }

    /**
     * @param  callable|array<string, mixed>|PromiseInterface|null  $callback
     * @return Factory
     */
    public static function fake($callback = null)
    {
        return static::shareFactory(static::configurationFactory()->fake($callback));
    }

    /** @return ResponseSequence */
    public static function fakeSequence(string $urlPattern = '*')
    {
        return static::shareFactory(static::configurationFactory())->fakeSequence($urlPattern);
    }

    /**
     * @param  bool  $prevent
     * @return Factory
     */
    public static function preventStrayRequests($prevent = true)
    {
        return static::shareFactory(static::configurationFactory()->preventStrayRequests($prevent));
    }

    /**
     * @param  string[]|null  $only
     * @return Factory
     */
    public static function allowStrayRequests($only = null)
    {
        return static::shareFactory(static::configurationFactory()->allowStrayRequests($only));
    }

    /** @return Factory */
    public static function record()
    {
        return static::shareFactory(static::configurationFactory()->record());
    }

    /**
     * @param  string  $url
     * @param  Response|\Psr\Http\Message\ResponseInterface|PromiseInterface|callable|int|string|array<mixed>|null|false  $callback
     * @return Factory
     */
    public static function stubUrl($url, $callback)
    {
        return static::shareFactory(static::configurationFactory()->stubUrl($url, $callback));
    }

    /** @return Factory */
    private static function configurationFactory()
    {
        $app = static::$app;
        $accessor = static::getFacadeAccessor();

        // Replacing or forgetting a singleton does not invalidate the facade's cached root.
        if ($app instanceof Container && $app->isShared(static::resolveBinding($app, $accessor))) {
            static::clearResolvedInstance($accessor);
        }

        return static::getFacadeRoot();
    }

    /**
     * @param  Factory  $factory
     * @return Factory
     */
    private static function shareFactory($factory)
    {
        $app = static::$app;
        if ($app instanceof Container) {
            // Registering an instance under the alias itself would detach it from the host binding.
            $binding = static::resolveBinding($app, static::getFacadeAccessor());
            if (! $app->isShared($binding)) {
                $app->instance($binding, $factory);
            }
        }

        return $factory;
    }

    private static function resolveBinding(Container $app, string $accessor): string
    {
        if (! $app->isAlias($accessor)) {
            return $accessor;
        }

        // Illuminate 5.0 keeps getAlias() protected, so resolve aliases in the container's scope.
        return (function () use ($accessor) {
            return $this->getAlias($accessor);
        })->call($app);
    }
}
