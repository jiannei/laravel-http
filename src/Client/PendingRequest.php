<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v7.30.7 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\CookieJarInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\CachingStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Jiannei\LaravelHttp\Support\Retry;
use Jiannei\LaravelHttp\Support\Traits\Macroable;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;

class PendingRequest
{
    use Macroable;

    /** @var Factory|null */
    protected $factory;

    /** @var string */
    protected $baseUrl = '';

    /** @var string */
    protected $bodyFormat = 'json';

    /** @var resource|string|null */
    protected $pendingBody;

    /** @var array<int, array<string, mixed>> */
    protected $pendingFiles = [];

    /** @var CookieJarInterface|null */
    protected $cookies;

    /** @var TransferStats|null */
    protected $transferStats;

    /** @var array<string, mixed> */
    protected $options = ['http_errors' => false];

    /** @var int */
    protected $tries = 1;

    /** @var int */
    protected $retryDelay = 100;

    /** @var callable[] */
    protected $beforeSendingCallbacks = [];

    /** @var callable[] */
    protected $stubCallbacks = [];

    /** @var callable[] */
    protected $middleware = [];

    /** @param  Factory|null  $factory */
    public function __construct($factory = null)
    {
        $this->factory = $factory;
    }

    /** @return $this */
    public function baseUrl(string $url)
    {
        $this->baseUrl = $url;

        return $this;
    }

    /**
     * @param  resource|string  $content
     * @param  string  $contentType
     * @return $this
     */
    public function withBody($content, $contentType)
    {
        $this->pendingBody = $content;

        return $this->bodyFormat('body')->contentType($contentType);
    }

    /** @return $this */
    public function asJson()
    {
        return $this->bodyFormat('json')->contentType('application/json');
    }

    /** @return $this */
    public function asForm()
    {
        return $this->bodyFormat('form_params')->contentType('application/x-www-form-urlencoded');
    }

    /**
     * @param  string  $name
     * @param  resource|string  $contents
     * @param  string|null  $filename
     * @param  array<string, string>  $headers
     * @return $this
     */
    public function attach($name, $contents, $filename = null, array $headers = [])
    {
        $file = ['name' => $name, 'contents' => $contents];
        if ($filename !== null) {
            $file['filename'] = $filename;
        }
        if ($headers) {
            $file['headers'] = $headers;
        }
        $this->pendingFiles[] = $file;

        return $this->asMultipart();
    }

    /** @return $this */
    public function asMultipart()
    {
        // Guzzle supplies the multipart boundary, including when switching from JSON.
        if (isset($this->options['headers'])) {
            $this->options['headers'] = array_diff_ukey($this->options['headers'], ['Content-Type' => null], 'strcasecmp');
        }

        return $this->bodyFormat('multipart');
    }

    /** @return $this */
    public function bodyFormat(string $format)
    {
        $this->bodyFormat = $format;

        return $this;
    }

    /** @return $this */
    public function contentType(string $contentType)
    {
        return $this->withHeaders(['Content-Type' => $contentType]);
    }

    /** @return $this */
    public function acceptJson()
    {
        return $this->accept('application/json');
    }

    /**
     * @param  string  $contentType
     * @return $this
     */
    public function accept($contentType)
    {
        return $this->withHeaders(['Accept' => $contentType]);
    }

    /**
     * @param  array<string, string|string[]>  $headers
     * @return $this
     */
    public function withHeaders(array $headers)
    {
        return $this->withOptions(['headers' => $headers]);
    }

    /** @return $this */
    public function withBasicAuth(string $username, string $password)
    {
        return $this->withOptions(['auth' => [$username, $password]]);
    }

    /**
     * @param  string  $username
     * @param  string  $password
     * @return $this
     */
    public function withDigestAuth($username, $password)
    {
        return $this->withOptions(['auth' => [$username, $password, 'digest']]);
    }

    /**
     * @param  string  $token
     * @param  string  $type
     * @return $this
     */
    public function withToken($token, $type = 'Bearer')
    {
        return $this->withHeaders(['Authorization' => trim($type.' '.$token)]);
    }

    /**
     * @param  array<string, string>  $cookies
     * @return $this
     */
    public function withCookies(array $cookies, string $domain)
    {
        $this->options['cookies'] = CookieJar::fromArray($cookies, $domain);

        return $this;
    }

    /** @return $this */
    public function withoutRedirecting()
    {
        $this->options['allow_redirects'] = false;

        return $this;
    }

    /** @return $this */
    public function withoutVerifying()
    {
        $this->options['verify'] = false;

        return $this;
    }

    /**
     * @param  string|resource|StreamInterface  $to
     * @return $this
     */
    public function sink($to)
    {
        $this->options['sink'] = $to;

        return $this;
    }

    /** @return $this */
    public function timeout(int $seconds)
    {
        $this->options['timeout'] = $seconds;

        return $this;
    }

    /** @return $this */
    public function retry(int $times, int $sleep = 0)
    {
        $this->tries = $times;
        $this->retryDelay = $sleep;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return $this
     */
    public function withOptions(array $options)
    {
        $this->options = $this->mergeOptions($options);

        return $this;
    }

    /** @return $this */
    public function withMiddleware(callable $middleware)
    {
        $this->middleware[] = $middleware;

        return $this;
    }

    /**
     * @param  callable  $callback
     * @return $this
     */
    public function beforeSending($callback)
    {
        $this->beforeSendingCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param  array<mixed>|string|null  $query
     * @return Response
     */
    public function get(string $url, $query = null)
    {
        return $this->send('GET', $url, $query === null ? [] : ['query' => $query]);
    }

    /**
     * @param  array<mixed>|string|null  $query
     * @return Response
     */
    public function head(string $url, $query = null)
    {
        return $this->send('HEAD', $url, $query === null ? [] : ['query' => $query]);
    }

    /**
     * @param  array<mixed>  $data
     * @return Response
     */
    public function post(string $url, array $data = [])
    {
        return $this->send('POST', $url, [$this->bodyFormat => $data]);
    }

    /**
     * @param  string  $url
     * @param  array<mixed>  $data
     * @return Response
     */
    public function patch($url, $data = [])
    {
        return $this->send('PATCH', $url, [$this->bodyFormat => $data]);
    }

    /**
     * @param  string  $url
     * @param  array<mixed>  $data
     * @return Response
     */
    public function put($url, $data = [])
    {
        return $this->send('PUT', $url, [$this->bodyFormat => $data]);
    }

    /**
     * @param  string  $url
     * @param  array<mixed>  $data
     * @return Response
     */
    public function delete($url, $data = [])
    {
        return $this->send('DELETE', $url, empty($data) ? [] : [$this->bodyFormat => $data]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return Response
     */
    public function send(string $method, string $url, array $options = [])
    {
        $url = ltrim(rtrim($this->baseUrl, '/').'/'.ltrim($url, '/'), '/');
        $options = $this->mergeOptions($options);

        if ($this->bodyFormat === 'body' && ($this->pendingBody !== null || is_array($options['body'] ?? null))) {
            $options['body'] = $this->pendingBody;
        } elseif ($this->bodyFormat === 'multipart' && (isset($options['multipart']) || $this->pendingFiles)) {
            $options['multipart'] = array_merge(
                $this->parseMultipartBodyFormat($options['multipart'] ?? []), $this->pendingFiles
            );
        }

        $this->pendingBody = null;
        $this->pendingFiles = [];
        $options['laravel_data'] = $this->parseRequestData($method, $url, $options);
        $onStats = $options['on_stats'] ?? null;
        $options['on_stats'] = function (TransferStats $stats) use ($onStats) {
            $this->transferStats = $stats;
            if ($onStats !== null) {
                $onStats($stats);
            }
        };

        // Guzzle 8 accepts a handler only when constructing the client.
        $handler = $options['handler'] ?? null;
        unset($options['handler']);
        $stack = null;
        if ($handler !== null) {
            // A nested redirect middleware would follow redirects outside our fake and recorder.
            $stack = $this->configureStack(
                $handler instanceof HandlerStack ? clone $handler : HandlerStack::create($handler)
            );
        }

        $streams = $this->tries > 1 ? $this->prepareStreams($options) : [];
        $sink = $this->tries > 1 ? ($options['sink'] ?? null) : null;
        if ($sink !== null) {
            // Let Guzzle use a separate temporary body per attempt. Only publish the final one.
            unset($options['sink']);
        }

        $response = Retry::run($this->tries, function ($attempt) use ($method, $url, $options, $streams, $stack) {
            if ($attempt > 1) {
                foreach ($streams as $entry) {
                    $entry[0]->seek($entry[1]);
                }
            }

            $this->transferStats = null;
            $this->cookies = null;

            try {
                $client = $stack === null ? $this->buildClient() : $this->createClient($stack);
                $response = new Response($client->request($method, $url, $options));
            } catch (TransferException $e) {
                // Guzzle 8 also reports timeouts before response headers as NetworkException.
                if ($e instanceof ConnectException || $e instanceof NetworkException) {
                    throw new ConnectionException($e->getMessage(), 0, $e);
                }

                throw $e;
            }

            $response->cookies = $this->cookies;
            $response->transferStats = $this->transferStats;

            return $attempt < $this->tries ? $response->throw() : $response;
        }, $this->retryDelay);

        if ($sink !== null) {
            $this->writeSink($sink, $response->toPsrResponse()->getBody());
        }

        return $this->tries > 1 ? $response->throw() : $response;
    }

    /**
     * Reuse wrappers so Guzzle cannot close a file between attempts. Cache pipes
     * only as the transport reads them, never while preparing assertion data.
     *
     * @param  array<string, mixed>  $options
     * @return array<int, array{StreamInterface, int}>
     */
    private function prepareStreams(array &$options): array
    {
        $streams = [];
        $wrap = function ($contents) use (&$streams) {
            if (! is_resource($contents) && ! $contents instanceof StreamInterface) {
                return $contents;
            }

            $stream = Utils::streamFor($contents);
            if (! $stream->isSeekable()) {
                $stream = new CachingStream($stream);
            }
            $streams[] = [$stream, $stream->tell()];

            return $stream;
        };

        if (isset($options['body'])) {
            $options['body'] = $wrap($options['body']);
        }
        foreach ($options['multipart'] ?? [] as $index => $part) {
            $options['multipart'][$index]['contents'] = $wrap($part['contents']);
        }

        return $streams;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<int, array<mixed>>
     */
    protected function parseMultipartBodyFormat(array $data)
    {
        $parts = [];
        foreach ($data as $key => $value) {
            $parts[] = is_array($value) ? $value : ['name' => $key, 'contents' => $value];
        }

        return $parts;
    }

    /**
     * Build assertion data without consuming raw streams or decoding binary payloads.
     *
     * @param  string  $method
     * @param  string  $url
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     */
    protected function parseRequestData($method, $url, array $options)
    {
        if (isset($options['body'])) {
            $body = $options['body'];
            if (! is_string($body)) {
                return [];
            }
            $headers = array_change_key_case($options['headers'] ?? []);
            $type = (array) ($headers['content-type'] ?? []);
            $type = strtolower($type[0] ?? '');
            if (strpos($type, 'json') !== false) {
                $data = json_decode($body, true);

                return is_array($data) ? $data : [];
            }
            if (strpos($type, 'application/x-www-form-urlencoded') === 0) {
                parse_str($body, $data);

                return $data;
            }

            return [];
        }

        foreach ([$this->bodyFormat, 'json', 'form_params', 'multipart'] as $format) {
            if (isset($options[$format])) {
                return is_array($options[$format]) ? $options[$format] : [];
            }
        }

        $query = $options['query'] ?? null;
        if ($query === null && in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            $query = parse_url($url, PHP_URL_QUERY);
        }
        if (is_string($query)) {
            parse_str($query, $data);

            return $data;
        }

        return is_array($query) ? $query : [];
    }

    /** @return Client */
    public function buildClient()
    {
        return $this->createClient($this->buildHandlerStack());
    }

    private function createClient(HandlerStack $stack): Client
    {
        return new Client(['handler' => $stack, 'cookies' => true]);
    }

    /** @return HandlerStack */
    public function buildHandlerStack()
    {
        return $this->configureStack(HandlerStack::create());
    }

    private function configureStack(HandlerStack $stack): HandlerStack
    {
        $stack->push($this->buildBeforeSendingHandler());
        $stack->push($this->buildRecorderHandler());
        $stack->push($this->buildStubHandler());
        foreach ($this->middleware as $middleware) {
            $stack->push($middleware);
        }

        return $stack;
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

    /** @return Closure */
    public function buildRecorderHandler()
    {
        return function ($handler) {
            return function ($request, $options) use ($handler) {
                $promise = $handler($request, $options);
                $factory = $this->factory;
                if ($factory === null) {
                    return $promise;
                }

                return $promise->then(function ($response) use ($factory, $request, $options) {
                    $factory->recordRequestResponsePair(
                        (new Request($request))->withData($options['laravel_data'] ?? []),
                        new Response($response)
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
                $outgoing = (new Request($request))->withData($options['laravel_data'] ?? []);
                foreach ($this->stubCallbacks as $callback) {
                    $response = $callback($outgoing, $options);
                    if ($response === null || $response === false) {
                        continue;
                    }

                    if ($response instanceof Response) {
                        $response = $response->toPsrResponse();
                    }
                    $promise = is_array($response) ? Factory::response($response) : Create::promiseFor($response);

                    // Stop on the first match: evaluating later rules consumes their sequences.
                    return isset($options['sink'])
                        ? $promise->then($this->sinkStubHandler($options['sink']))
                        : $promise;
                }

                return $handler($request, $options);
            };
        };
    }

    /**
     * @param  string|resource|StreamInterface  $sink
     * @return Closure
     */
    protected function sinkStubHandler($sink)
    {
        return function ($response) use ($sink) {
            $this->writeSink($sink, $response->getBody());

            return $response;
        };
    }

    /**
     * @param  string|resource|StreamInterface  $sink
     * @return void
     */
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

    /**
     * @param  RequestInterface  $request
     * @param  array<string, mixed>  $options
     * @return RequestInterface
     */
    public function runBeforeSendingCallbacks($request, array $options)
    {
        $this->cookies = $options['cookies'] ?? null;
        $outgoing = (new Request($request))->withData($options['laravel_data'] ?? []);
        foreach ($this->beforeSendingCallbacks as $callback) {
            $callback($outgoing, $options);
        }

        return $request;
    }

    /**
     * @param  array<string, mixed>  ...$options
     * @return array<string, mixed>
     */
    public function mergeOptions(...$options)
    {
        $merged = $this->options;
        foreach ($options as $set) {
            // Guzzle applies auth after headers, so remove credentials from previous calls.
            if (is_array($set['auth'] ?? null) && isset($merged['headers'])) {
                $merged['headers'] = array_diff_ukey($merged['headers'], ['Authorization' => null], 'strcasecmp');
            }
            if (is_array($set['headers'] ?? null) && isset(array_change_key_case($set['headers'])['authorization'])) {
                unset($merged['auth']);
            }

            foreach ($set as $key => $value) {
                if ($key === 'headers' && is_array($value)) {
                    $value = $this->mergeHeaders($merged[$key] ?? [], $value);
                } elseif (is_array($value) && is_array($merged[$key] ?? null)) {
                    if (in_array($key, ['query', 'json', 'form_params'], true)) {
                        // The verb helpers pass an empty array when no payload was supplied.
                        $value = $value ? $this->mergeData($merged[$key], $value) : $merged[$key];
                    } elseif (in_array($key, ['curl', 'allow_redirects'], true)) {
                        $value = array_replace($merged[$key], $value);
                    } elseif ($key === 'multipart') {
                        $value = array_merge($merged[$key], $value);
                    }
                }
                $merged[$key] = $value;
            }
        }

        return $merged;
    }

    /**
     * @param  array<string, string|string[]>  $defaults
     * @param  array<string, string|string[]>  $headers
     * @return array<string, string|string[]>
     */
    private function mergeHeaders(array $defaults, array $headers): array
    {
        $byName = [];
        foreach ([$defaults, $headers] as $set) {
            foreach ($set as $name => $value) {
                $byName[strtolower($name)] = [$name, $value];
            }
        }

        return array_column($byName, 1, 0);
    }

    /**
     * @param  array<mixed>  $defaults
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function mergeData(array $defaults, array $data): array
    {
        // Lists are values, not maps: replacing a shorter list must not retain its old tail.
        if (array_values($defaults) === $defaults || array_values($data) === $data) {
            return $data;
        }

        foreach ($data as $key => $value) {
            $defaults[$key] = is_array($value) && is_array($defaults[$key] ?? null)
                ? $this->mergeData($defaults[$key], $value)
                : $value;
        }

        return $defaults;
    }

    /**
     * @param  callable|iterable<callable>  $callback
     * @return $this
     */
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
}
