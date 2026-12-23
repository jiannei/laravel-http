<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v7.30.7 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Support\Facades;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade as IlluminateFacade;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\PendingRequest;
use Jiannei\LaravelHttp\Client\Response;
use Jiannei\LaravelHttp\Client\ResponseSequence;

/**
 * @method static PendingRequest accept(string $contentType)
 * @method static PendingRequest acceptJson()
 * @method static PendingRequest asForm()
 * @method static PendingRequest asJson()
 * @method static PendingRequest asMultipart()
 * @method static PendingRequest attach(string $name, resource|string $contents, string|null $filename = null, array<string, string> $headers = [])
 * @method static PendingRequest baseUrl(string $url)
 * @method static PendingRequest beforeSending(callable $callback)
 * @method static PendingRequest bodyFormat(string $format)
 * @method static PendingRequest contentType(string $contentType)
 * @method static PendingRequest retry(int $times, int $sleep = 0)
 * @method static PendingRequest sink(resource|string|\Psr\Http\Message\StreamInterface $to)
 * @method static PendingRequest stub(callable $callback)
 * @method static PendingRequest timeout(int $seconds)
 * @method static PendingRequest withBasicAuth(string $username, string $password)
 * @method static PendingRequest withBody(resource|string $content, string $contentType)
 * @method static PendingRequest withCookies(array<string, string> $cookies, string $domain)
 * @method static PendingRequest withDigestAuth(string $username, string $password)
 * @method static PendingRequest withHeaders(array<string, string|string[]> $headers)
 * @method static PendingRequest withMiddleware(callable $middleware)
 * @method static PendingRequest withOptions(array<string, mixed> $options)
 * @method static PendingRequest withToken(string $token, string $type = 'Bearer')
 * @method static PendingRequest withoutRedirecting()
 * @method static PendingRequest withoutVerifying()
 * @method static Response delete(string $url, array<mixed> $data = [])
 * @method static Response get(string $url, array<mixed>|string|null $query = null)
 * @method static Response head(string $url, array<mixed>|string|null $query = null)
 * @method static Response patch(string $url, array<mixed> $data = [])
 * @method static Response post(string $url, array<mixed> $data = [])
 * @method static Response put(string $url, array<mixed> $data = [])
 * @method static Response send(string $method, string $url, array<string, mixed> $options = [])
 * @method static PromiseInterface response(array<mixed>|string|null $body = null, int $status = 200, array<string, string|string[]> $headers = [])
 * @method static Factory fake(mixed $callback = null)
 * @method static Factory stubUrl(string $url, mixed $callback)
 * @method static ResponseSequence sequence(array<mixed> $responses = [])
 * @method static ResponseSequence fakeSequence(string $url = '*')
 * @method static Collection<int, array{\Jiannei\LaravelHttp\Client\Request, Response}> recorded(callable|null $callback = null)
 * @method static void assertSent(callable $callback)
 * @method static void assertNotSent(callable $callback)
 * @method static void assertNothingSent()
 * @method static void assertSentCount(int $count)
 * @method static void assertSequencesAreEmpty()
 * @method static void macro(string $name, callable $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool hasMacro(string $name)
 *
 * @see Factory
 */
class Http extends IlluminateFacade
{
    /** @return class-string<Factory> */
    protected static function getFacadeAccessor()
    {
        return Factory::class;
    }

    /**
     * @param  string  $method
     * @param  array<array-key, mixed>  $args
     * @return mixed
     */
    public static function __callStatic($method, $args)
    {
        $result = parent::__callStatic($method, $args);

        if (in_array(strtolower($method), ['fake', 'fakesequence', 'stuburl'], true)
            && static::$app instanceof Container && ! static::$app->isShared(static::getFacadeAccessor())) {
            // Share the transient factory, not the sequence returned by fakeSequence().
            static::swap(static::getFacadeRoot());
        }

        return $result;
    }
}
