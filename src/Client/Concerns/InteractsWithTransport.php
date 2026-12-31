<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client\Concerns;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Str;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Events\ConnectionFailed;
use Jiannei\LaravelHttp\Client\Events\RequestSending;
use Jiannei\LaravelHttp\Client\Events\ResponseReceived;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\Response;
use Jiannei\LaravelHttp\Client\StrayRequestException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;

/** @internal */
trait InteractsWithTransport
{
    /** @var Client|null */
    protected $client;

    /** @var callable|null */
    protected $handler;

    /** @var Request|null */
    protected $request;

    /** @var \GuzzleHttp\Cookie\CookieJarInterface|null */
    protected $cookies;

    /** @var array{source: CookieJar, jar: CookieJar}|null */
    private $cookieSnapshot;

    /** @var TransferStats|null */
    protected $transferStats;

    /** @var callable[] */
    protected $stubCallbacks = [];

    /** @var bool */
    protected $preventStrayRequests = false;

    /** @var string[] */
    protected $allowedStrayRequestUrls = [];

    /** @return $this */
    public function setClient(Client $client)
    {
        $this->client = $client;

        return $this;
    }

    /** @return $this */
    public function setHandler($handler)
    {
        $this->handler = $handler;

        return $this;
    }

    /** @return Client */
    public function buildClient()
    {
        if ($this->client === null) {
            return $this->createClient($this->buildHandlerStack());
        }

        // Never let a client supplied for tests bypass a fake or an explicit network guard.
        if ($this->preventStrayRequests || $this->stubCallbacks) {
            $config = $this->client->getConfig();
            $config['handler'] = $this->stackFor($config['handler']);

            return new Client($config);
        }

        return $this->client;
    }

    /** @return Client */
    public function createClient($handlerStack)
    {
        return new Client(['handler' => $handlerStack, 'cookies' => true]);
    }

    /** @return HandlerStack */
    public function buildHandlerStack()
    {
        return $this->stackFor($this->handler);
    }

    private function stackFor($handler): HandlerStack
    {
        // Nesting two redirect middlewares could follow Location outside the guard.
        $stack = $handler instanceof HandlerStack ? clone $handler : HandlerStack::create($handler);

        return $this->pushHandlers($stack);
    }

    /** @return HandlerStack */
    public function pushHandlers($handlerStack)
    {
        foreach ($this->middleware as $middleware) {
            $handlerStack->push($middleware);
        }
        $handlerStack->push($this->buildBeforeSendingHandler());
        $handlerStack->push($this->buildRecorderHandler());
        $handlerStack->push($this->buildStubHandler());

        return $handlerStack;
    }

    /** @return Closure */
    public function buildBeforeSendingHandler()
    {
        return function ($handler) {
            return function ($request, $options) use ($handler) {
                // Guzzle reuses the original options when following a Location header.
                if (! empty($options['__redirect_count'])
                    && in_array($request->getMethod(), ['GET', 'HEAD'], true)
                    && $request->getBody()->getSize() === 0) {
                    parse_str($request->getUri()->getQuery(), $options['laravel_data']);
                }

                return $handler($this->runBeforeSendingCallbacks($request, $options), $options);
            };
        };
    }

    private function outgoingRequest(RequestInterface $request, array $options): Request
    {
        return (new Request($request))->withData($options['laravel_data'] ?? [])
            ->setRequestAttributes($this->attributes);
    }

    /** @return RequestInterface */
    public function runBeforeSendingCallbacks($request, array $options)
    {
        $this->cookies = $options['cookies'] ?? null;
        $this->request = $this->outgoingRequest($request, $options);
        $this->dispatchEvent(new RequestSending($this->request));

        foreach ($this->beforeSendingCallbacks as $callback) {
            $result = $this->withCallbackRequest(function ($pending) use ($callback, $request, $options) {
                return $callback($this->outgoingRequest($request, $options), $options, $pending);
            });
            if ($result instanceof RequestInterface) {
                $request = $result;
            } elseif ($result instanceof Request) {
                $request = $result->toPsrRequest();
            }
        }

        return $request;
    }

    /** @return Closure */
    public function buildRecorderHandler()
    {
        return function ($handler) {
            return function ($request, $options) use ($handler) {
                $promise = $handler($request, $options);
                if ($this->factory === null) {
                    return $promise;
                }

                return $promise->then(function ($response) use ($request, $options) {
                    $this->factory->recordRequestResponsePair(
                        $this->outgoingRequest($request, $options), $this->newResponse($response)
                    );

                    return $response;
                });
            };
        };
    }

    /** @return Closure */
    public function buildStubHandler()
    {
        return function ($handler) {
            return function ($request, $options) use ($handler) {
                $outgoing = $this->outgoingRequest($request, $options);
                $response = null;
                foreach ($this->stubCallbacks as $callback) {
                    // Overlapping sequences advance even after a hit. Filter callback results, not URL shorthand.
                    $candidate = $callback($outgoing, $options);
                    // A known failure stops further sequence consumption, even after an earlier hit.
                    // Never wait for a pending fake here: it may need another pool item to start.
                    if ($candidate instanceof PromiseInterface && $candidate->getState() === PromiseInterface::REJECTED) {
                        return $candidate;
                    }
                    if ($response === null && $candidate) {
                        $response = $candidate;
                    }
                }

                if ($response === null) {
                    if (! $this->isAllowedRequestUrl($outgoing->url())) {
                        throw new StrayRequestException($outgoing->url());
                    }

                    if ($this->preventStrayRequests || $this->stubCallbacks) {
                        // A resolved stack may itself follow redirects. Only the outer stack
                        // can re-check each Location against the stubs and the allow list.
                        $options['allow_redirects'] = false;
                    }

                    return $handler($request, $options);
                }

                if ($response instanceof Response) {
                    $response = $response->toPsrResponse();
                }
                $promise = is_array($response) ? Factory::response($response) : Create::promiseFor($response);

                // Resolving a pending fake here would serialize the entire pool.
                return $promise->then(function ($response) use ($request, $options) {
                    if (isset($options['on_stats'])) {
                        $options['on_stats'](new TransferStats($request, $response));
                    }
                    if (isset($options['sink'])) {
                        $this->writeSink($options['sink'], $response->getBody());
                    }

                    return $response;
                });
            };
        };
    }

    /** @return $this */
    public function stub($callback)
    {
        $this->stubCallbacks = [];
        if (is_callable($callback)) {
            $this->stubCallbacks[] = $callback;
        } else {
            foreach ($callback as $stub) {
                $this->stubCallbacks[] = $stub;
            }
        }

        return $this;
    }

    /** @return $this */
    public function preventStrayRequests($prevent = true)
    {
        $this->preventStrayRequests = $prevent;

        return $this;
    }

    /** @return $this */
    public function allowStrayRequests(array $only)
    {
        $this->allowedStrayRequestUrls = array_values($only);

        return $this;
    }

    /** @return bool */
    public function isAllowedRequestUrl($url)
    {
        if (! $this->preventStrayRequests) {
            return true;
        }
        foreach ($this->allowedStrayRequestUrls as $pattern) {
            if (Str::is($pattern, $url)) {
                return true;
            }
        }

        return false;
    }

    /** Snapshot the in-memory jar at send time. Custom and persistent jars are caller-managed. */
    private function snapshotCookies($source)
    {
        if (! $source instanceof CookieJar || get_class($source) !== CookieJar::class) {
            return $source;
        }

        // Keep Set-Cookie changes across retries, unless the callback supplies a new jar.
        if (($this->cookieSnapshot['source'] ?? null) !== $source) {
            $jar = clone $source;
            $jar->clear();
            foreach ($source as $cookie) {
                $jar->setCookie(clone $cookie);
            }
            $this->cookieSnapshot = ['source' => $source, 'jar' => $jar];
        }

        return $this->cookieSnapshot['jar'];
    }

    /** @return \Psr\Http\Message\ResponseInterface|\GuzzleHttp\Promise\PromiseInterface */
    protected function sendRequest($method, $url, array $input, $async, $bufferSink)
    {
        $this->transferStats = $this->cookies = $this->request = null;
        $options = $this->normalizeRequestOptions($this->mergeOptions($input));
        if ($async && isset($options['cookies'])) {
            $options['cookies'] = $this->snapshotCookies($options['cookies']);
        }
        $options['laravel_data'] = $this->parseRequestData($method, $url, $options, $input);
        $onStats = $options['on_stats'] ?? null;
        $options['on_stats'] = function (TransferStats $stats) use ($onStats) {
            $result = $onStats === null ? null : $onStats($stats);
            $this->transferStats = $result instanceof TransferStats ? $result : $stats;
        };

        if ($bufferSink) {
            // StreamHandler otherwise resolves at headers, moving body errors outside the retry loop.
            $options['stream'] = false;
            unset($options['sink']);
        }

        // Guzzle 8 accepts a handler only at client construction time.
        $client = isset($options['handler'])
            ? $this->createClient($this->stackFor($options['handler']))
            : $this->buildClient();
        unset($options['handler']);

        return $async ? $client->requestAsync($method, $url, $options) : $client->request($method, $url, $options);
    }

    protected function newResponse($response)
    {
        $response = new Response($response);
        if ($this->truncateExceptionsAt === false) {
            $response->dontTruncateExceptions();
        } elseif ($this->truncateExceptionsAt !== null) {
            $response->truncateExceptionsAt($this->truncateExceptionsAt);
        }

        return $response;
    }

    private function populateResponse($message): Response
    {
        $response = $this->newResponse($message);
        $response->cookies = $this->cookies;
        $response->transferStats = $this->transferStats;

        return $response;
    }

    private function receiveResponse($message): Response
    {
        $response = $this->populateResponse($message);
        if ($this->request !== null) {
            $this->dispatchEvent(new ResponseReceived($this->request, $response));
        }
        foreach ($this->afterResponseCallbacks as $callback) {
            $result = $callback($response, $this->request);
            if ($result instanceof Response) {
                $response = $result;
            }
        }

        return $response;
    }

    /** @return Response|\Throwable */
    private function transportFailure(TransferException $error, $async)
    {
        if (! method_exists($error, 'getRequest')) {
            return $error;
        }

        $request = (new Request($error->getRequest()))->setRequestAttributes($this->attributes);
        // Only these middleware errors carry a completed response. A failed body
        // transfer can also expose 200 headers (RequestException on Guzzle 6/7).
        $message = $error instanceof BadResponseException || $error instanceof TooManyRedirectsException
            ? $error->getResponse() : null;
        $response = $message === null ? null : $this->populateResponse($message);
        if (! $async && $this->factory !== null) {
            $this->factory->recordRequestResponsePair($request, $response);
        }

        if ($response !== null) {
            return $async ? $response : ($response->toException() ?? new ConnectionException($error->getMessage(), 0, $error));
        }

        $exception = new ConnectionException($error->getMessage(), 0, $error);
        $this->dispatchEvent(new ConnectionFailed($request, $exception));

        return $exception;
    }

    private function dispatchEvent($event)
    {
        $dispatcher = $this->factory === null ? null : $this->factory->getDispatcher();
        if ($dispatcher !== null) {
            $method = method_exists($dispatcher, 'dispatch') ? 'dispatch' : 'fire';
            $dispatcher->{$method}($event);
        }
    }

    /** @param  string|resource|StreamInterface  $sink */
    private function writeSink($sink, StreamInterface $body)
    {
        $target = Utils::streamFor(is_string($sink) ? Utils::tryFopen($sink, 'wb') : $sink);
        try {
            if ($body->isSeekable()) {
                $body->rewind();
            }
            Utils::copyToStream($body, $target);
            if ($target->isSeekable()) {
                $target->rewind();
            }
            if ($body->isSeekable()) {
                $body->rewind();
            }
        } finally {
            if (is_resource($sink)) {
                // The caller owns the resource, not the temporary PSR-7 wrapper.
                $target->detach();
            }
        }
    }
}
