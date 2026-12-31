<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use Closure;
use Exception;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Support\Arrayable;
use Jiannei\LaravelHttp\Client\Promises\FluentPromise;
use Jiannei\LaravelHttp\Client\Promises\LazyPromise;
use Jiannei\LaravelHttp\Support\HigherOrderWhenProxy;
use Jiannei\LaravelHttp\Support\Retry;
use Jiannei\LaravelHttp\Support\Traits\Macroable;
use JsonSerializable;
use Psr\Http\Message\StreamInterface;
use Throwable;

class PendingRequest
{
    use Concerns\InteractsWithTransport;
    use Concerns\PreparesRequestOptions;
    use Macroable;

    /** @var Factory|null */
    protected $factory;

    /** @var string */
    protected $baseUrl = '';

    /** @var array<string, mixed> */
    protected $urlParameters = [];

    /** @var string */
    protected $bodyFormat = 'json';

    /** @var resource|string|StreamInterface|null */
    protected $pendingBody;

    /** @var array<int, array<string, mixed>> */
    protected $pendingFiles = [];

    /** @var array<array-key, mixed> */
    protected $attributes = [];

    /** @var int|int[] */
    protected $tries = 1;

    /** @var int|Closure */
    protected $retryDelay = 0;

    /** @var callable|null */
    protected $retryWhenCallback;

    /** @var bool */
    protected $retryThrow = true;

    /** @var callable|null */
    protected $throwCallback;

    /** @var callable|null */
    protected $throwIfCallback;

    /** @var int|false|null */
    protected $truncateExceptionsAt;

    /** @var callable[] */
    protected $beforeSendingCallbacks = [];

    /** @var callable[] */
    protected $afterResponseCallbacks = [];

    /** @var callable[] */
    protected $middleware;

    /** @var bool */
    protected $async = false;

    /** @var PromiseInterface|null */
    protected $promise;

    /** @var self|null Original builder of this asynchronous execution. */
    private $asyncOwner;

    /** @param  Factory|null  $factory */
    public function __construct($factory = null, $middleware = [])
    {
        $this->factory = $factory;
        $this->middleware = $middleware;
    }

    /** @return $this */
    public function baseUrl(string $url)
    {
        $this->baseUrl = $url;

        return $this;
    }

    /** @return $this */
    public function withUrlParameters(array $parameters = [])
    {
        $this->urlParameters = array_merge($this->urlParameters, $parameters);

        return $this;
    }

    /** @return $this */
    public function withQueryParameters(array $parameters)
    {
        $this->options = array_merge_recursive($this->options, ['query' => $parameters]);

        return $this;
    }

    /**
     * @param  resource|string|StreamInterface  $content
     * @return $this
     */
    public function withBody($content, $contentType = 'application/json')
    {
        $this->pendingBody = $this->normalizeBody($content);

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
     * @param  string|array  $name
     * @param  resource|string|StreamInterface  $contents
     * @param  string|null  $filename
     * @param  array<string, string>  $headers
     * @return $this
     */
    public function attach($name, $contents = '', $filename = null, array $headers = [])
    {
        if (is_array($name)) {
            foreach ($name as $file) {
                $this->attach(...$file);
            }

            return $this;
        }

        $file = ['name' => $name, 'contents' => $contents, 'headers' => $headers];
        if ($filename !== null) {
            $file['filename'] = $filename;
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
        return $this->replaceHeaders(['Content-Type' => $contentType]);
    }

    /** @return $this */
    public function acceptJson()
    {
        return $this->accept('application/json');
    }

    /** @return $this */
    public function accept($contentType)
    {
        return $this->withHeader('Accept', $contentType);
    }

    /** @return $this */
    public function withHeader($name, $value)
    {
        return $this->withHeaders([$name => $value]);
    }

    /** @return $this */
    public function withHeaders(array $headers)
    {
        $byName = [];
        foreach ($headers as $name => $value) {
            $byName[strtolower($name)] = [$name, $value];
        }
        $options = ['headers' => array_column($byName, 1, 0)];
        $this->options = array_merge_recursive($this->withoutStaleCredentials($this->options, $options), $options);

        return $this;
    }

    /** @return $this */
    public function replaceHeaders(array $headers)
    {
        $this->options = $this->withoutStaleCredentials($this->options, ['headers' => $headers]);
        $this->options['headers'] = array_merge($this->options['headers'] ?? [], $headers);

        return $this;
    }

    /** @return $this */
    public function withBasicAuth(
        string $username,
        #[\SensitiveParameter]
        string $password
    ) {
        return $this->withOptions(['auth' => [$username, $password]]);
    }

    /** @return $this */
    public function withDigestAuth(
        $username,
        #[\SensitiveParameter]
        $password
    ) {
        return $this->withOptions(['auth' => [$username, $password, 'digest']]);
    }

    /** @return $this */
    public function withNtlmAuth(
        $username,
        #[\SensitiveParameter]
        $password
    ) {
        return $this->withOptions(['auth' => [$username, $password, 'ntlm']]);
    }

    /** @return $this */
    public function withToken(
        #[\SensitiveParameter]
        $token,
        $type = 'Bearer'
    ) {
        return $this->replaceHeaders(['Authorization' => trim($type.' '.$token)]);
    }

    /** @return $this */
    public function withUserAgent($userAgent)
    {
        return $this->replaceHeaders(['User-Agent' => trim($userAgent)]);
    }

    /** @return $this */
    public function withCookies(array $cookies, string $domain)
    {
        $this->options['cookies'] = CookieJar::fromArray($cookies, $domain);

        return $this;
    }

    /** @return $this */
    public function maxRedirects(int $max)
    {
        return $this->withOptions(['allow_redirects' => ['max' => $max]]);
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
    public function timeout($seconds)
    {
        $this->options['timeout'] = $seconds;

        return $this;
    }

    /** @return $this */
    public function connectTimeout($seconds)
    {
        $this->options['connect_timeout'] = $seconds;

        return $this;
    }

    /**
     * @param  int|int[]  $times
     * @param  int|Closure  $sleepMilliseconds
     * @param  (callable(Throwable|null, static, string|null): bool)|null  $when
     * @return $this
     */
    public function retry($times, $sleepMilliseconds = 0, $when = null, $throw = true)
    {
        $this->tries = $times;
        $this->retryDelay = $sleepMilliseconds;
        $this->retryWhenCallback = $when;
        $this->retryThrow = $throw;

        return $this;
    }

    /** @return $this */
    public function withMiddleware(callable $middleware)
    {
        $this->middleware[] = $middleware;

        return $this;
    }

    /** @return $this */
    public function withRequestMiddleware(callable $middleware)
    {
        return $this->withMiddleware(Middleware::mapRequest($middleware));
    }

    /** @return $this */
    public function withResponseMiddleware(callable $middleware)
    {
        return $this->withMiddleware(Middleware::mapResponse($middleware));
    }

    /** @return $this */
    public function withAttributes($attributes)
    {
        $this->attributes = array_merge_recursive($this->attributes, $attributes);

        return $this;
    }

    /** @return $this */
    public function beforeSending($callback)
    {
        $this->beforeSendingCallbacks[] = $callback;

        return $this;
    }

    /** @return $this */
    public function afterResponse(callable $callback)
    {
        $this->afterResponseCallbacks[] = $callback;

        return $this;
    }

    /** @return $this */
    public function throw($callback = null)
    {
        $this->throwCallback = $callback ?: static function () {};

        return $this;
    }

    /** @return $this */
    public function throwIf($condition)
    {
        if (is_callable($condition)) {
            $this->throwIfCallback = $condition;
        }

        return $condition ? $this->throw(func_get_args()[1] ?? null) : $this;
    }

    /** @return $this */
    public function throwUnless($condition)
    {
        return $this->throwIf(is_callable($condition) ? function ($response) use ($condition) {
            return ! $condition($response);
        } : ! $condition);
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

    /** @return mixed */
    public function when($value = null, $callback = null, $default = null)
    {
        return $this->conditional(false, func_num_args(), $value, $callback, $default);
    }

    /** @return mixed */
    public function unless($value = null, $callback = null, $default = null)
    {
        return $this->conditional(true, func_num_args(), $value, $callback, $default);
    }

    private function conditional($negate, $arguments, $value, $callback, $default)
    {
        $value = $value instanceof Closure ? $value($this) : $value;
        $condition = (bool) $value !== $negate;
        if ($arguments < 2) {
            return new HigherOrderWhenProxy($this, $negate, $arguments === 0 ? null : $condition);
        }

        $action = $condition ? $callback : $default;

        return $action === null ? $this : ($action($this, $value) ?? $this);
    }

    /** @return $this */
    public function dump()
    {
        $values = func_get_args();

        return $this->beforeSending(function (Request $request, array $options) use ($values) {
            foreach (array_merge($values, [$request, $options]) as $value) {
                if (function_exists('dump')) {
                    dump($value);
                } else {
                    var_dump($value);
                }
            }
        });
    }

    /** @return $this */
    public function dd()
    {
        return $this->dump(...func_get_args())->beforeSending(static function () {
            exit(1);
        });
    }

    /** @return Response|PromiseInterface */
    public function get(string $url, $query = null)
    {
        return $this->send('GET', $url, func_num_args() === 1 ? [] : ['query' => $query]);
    }

    /** @return Response|PromiseInterface */
    public function head(string $url, $query = null)
    {
        return $this->send('HEAD', $url, func_num_args() === 1 ? [] : ['query' => $query]);
    }

    /**
     * @param  array|Arrayable|JsonSerializable  $data
     * @return Response|PromiseInterface
     */
    public function query(string $url, $data = [])
    {
        return $this->send('QUERY', $url, [$this->bodyFormat => $data]);
    }

    /**
     * @param  array|Arrayable|JsonSerializable  $data
     * @return Response|PromiseInterface
     */
    public function post(string $url, $data = [])
    {
        return $this->send('POST', $url, [$this->bodyFormat => $data]);
    }

    /**
     * @param  array|Arrayable|JsonSerializable  $data
     * @return Response|PromiseInterface
     */
    public function patch(string $url, $data = [])
    {
        return $this->send('PATCH', $url, [$this->bodyFormat => $data]);
    }

    /**
     * @param  array|Arrayable|JsonSerializable  $data
     * @return Response|PromiseInterface
     */
    public function put(string $url, $data = [])
    {
        return $this->send('PUT', $url, [$this->bodyFormat => $data]);
    }

    /**
     * @param  array|Arrayable|JsonSerializable  $data
     * @return Response|PromiseInterface
     */
    public function delete(string $url, $data = [])
    {
        return $this->send('DELETE', $url, empty($data) ? [] : [$this->bodyFormat => $data]);
    }

    /** @return $this */
    public function async(bool $async = true)
    {
        $this->async = $async;

        return $this;
    }

    /** @return PromiseInterface|null */
    public function getPromise()
    {
        return $this->promise;
    }

    /** @return array<array-key, Response|Throwable> */
    public function pool(callable $callback, $concurrency = 0)
    {
        $pool = new Pool($this->factory);
        $callback($pool);

        return $pool->wait($concurrency);
    }

    /** @return Batch */
    public function batch(callable $callback)
    {
        $batch = new Batch($this->factory);
        $callback($batch);

        return $batch;
    }

    /** @return Response|LazyPromise */
    public function send(string $method, string $url, array $options = [])
    {
        if (strpos($url, 'http://') !== 0 && strpos($url, 'https://') !== 0) {
            $url = ltrim(rtrim($this->baseUrl, '/').'/'.ltrim($url, '/'), '/');
        }
        $url = $this->expandUrlParameters($url);
        $options = $this->parseHttpOptions($options);
        $async = $this->async;
        $retry = new Retry($this->tries, $this->retryDelay);
        $streams = [];
        $sink = null;

        if ($retry->attempts() > 1) {
            // Snapshot only replayable inputs, never credentials or other mutable request options.
            $options = array_replace_recursive(array_intersect_key($this->options, ['body' => true, 'multipart' => true]), $options);
            $streams = $this->prepareStreams($options);
            $sink = $options['sink'] ?? $this->options['sink'] ?? null;
        }

        // Freeze configuration before lazy dispatch. The factory, fake sequences and
        // handler stay shared, but request/response state belongs to this send only.
        $pending = $async ? clone $this : $this;
        if ($async) {
            $pending->asyncOwner = $this;
            $pending->snapshotCookies($options['cookies'] ?? $this->options['cookies'] ?? null);
        }

        $send = static function ($attempt, $delay = null) use ($pending, $method, $url, $options, $streams, $async, $sink) {
            if ($attempt > 1) {
                foreach ($streams as $entry) {
                    $entry[0]->seek($entry[1]);
                }
            }
            if ($delay !== null) {
                $options['delay'] = $delay;
            }

            return $pending->sendRequest($method, $url, $options, $async, $sink !== null);
        };

        if ($async) {
            return $this->promise = $pending->promise = new LazyPromise(function () use ($pending, $send, $method, $retry, $sink) {
                $promise = new FluentPromise($pending->makePromise($send, $method, $retry, $sink));
                if ($this->promise === $pending->promise) {
                    $this->promise = $promise;
                }

                return $pending->promise = $promise;
            });
        }

        return $this->sendSynchronously($send, $retry, $sink);
    }

    /** Only builder configuration can flow back from a callback, never an in-flight transfer. */
    private function requestConfiguration(): array
    {
        $config = get_object_vars($this);
        unset($config['asyncOwner'], $config['promise'], $config['request'], $config['transferStats'],
            $config['cookies'], $config['cookieSnapshot']);

        return $config;
    }

    /** Preserve callback identity until the builder is reconfigured or used for another send. */
    private function withCallbackRequest(Closure $invoke)
    {
        $owner = $this->asyncOwner;
        if ($owner === null || $owner->promise !== $this->promise || $owner->requestConfiguration() !== $this->requestConfiguration()) {
            return $invoke($this);
        }

        $result = $invoke($owner);
        if ($owner->promise === $this->promise) {
            foreach ($owner->requestConfiguration() as $key => $value) {
                if ($value !== $this->{$key}) {
                    $this->{$key} = $value;
                }
            }
        }

        return $result;
    }

    private function sendSynchronously(Closure $send, Retry $retry, $sink): Response
    {
        $shouldRetry = $response = null;
        $attemptRequest = function ($attempt) use ($send, $retry, &$shouldRetry, &$response) {
            $shouldRetry = $response = null;
            try {
                $message = $send($attempt);
            } catch (TransferException $e) {
                $failure = $this->transportFailure($e, false);
                if ($failure instanceof RequestException) {
                    $response = $failure->response;
                }

                throw $failure;
            }

            $response = $this->receiveResponse($message);
            if ($response->successful()) {
                return $response;
            }

            // Mark the decision as made before calling user code. If it throws, do not call it again.
            $shouldRetry = false;
            $shouldRetry = $this->retryWhenCallback === null || ($this->retryWhenCallback)(
                $response->toException(), $this, $this->request === null ? null : $this->request->method()
            );
            if ($this->shouldThrow($response)) {
                $response->throw($this->throwCallback);
            }
            if (($attempt < $retry->attempts() && $shouldRetry) || ($retry->attempts() > 1 && $this->retryThrow)) {
                $response->throw();
            }

            return $response;
        };

        try {
            return $retry->run($attemptRequest, function ($error) use (&$shouldRetry) {
                if ($error instanceof StrayRequestException) {
                    return false;
                }

                return $shouldRetry ?? ($this->retryWhenCallback === null || ($this->retryWhenCallback)(
                    $error, $this, $this->request === null ? null : $this->request->method()
                ));
            });
        } finally {
            if ($sink !== null && $response !== null) {
                $this->writeSink($sink, $response->toPsrResponse()->getBody());
            }
        }
    }

    private function shouldThrow(Response $response): bool
    {
        return $this->throwCallback !== null && ($this->throwIfCallback === null || ($this->throwIfCallback)($response));
    }

    private function makePromise(Closure $send, $method, Retry $retry, $sink, $attempt = 1, $delay = null): PromiseInterface
    {
        try {
            $promise = $send($attempt, $delay);
        } catch (TransferException $e) {
            $promise = Create::rejectionFor($e);
        }

        return $promise->then(function ($message) {
            return $this->receiveResponse($message);
        })->otherwise(function ($error) {
            if ($error instanceof StrayRequestException) {
                throw $error;
            }

            return $error instanceof TransferException ? $this->transportFailure($error, true) : Create::exceptionFor($error);
        })->then(function ($result) use ($send, $method, $retry, $sink, $attempt) {
            $success = $result instanceof Response && $result->successful();
            if (! $success) {
                try {
                    $again = $this->retryWhenCallback === null || $this->withCallbackRequest(function ($pending) use ($result, $method) {
                        $error = $result instanceof Response ? $result->toException() : $result;

                        return ($this->retryWhenCallback)($error, $pending, $method);
                    });
                } catch (Exception $whenFailure) {
                    $again = false;
                }
                if ($again && $attempt < $retry->attempts()) {
                    // The predicate can change the exception summary on this response.
                    $error = $result instanceof Response ? $result->toException() : $result;

                    return $this->makePromise($send, $method, $retry, $sink, $attempt + 1, $retry->delay($attempt, $error));
                }
            }

            if ($sink !== null && $result instanceof Response) {
                $this->writeSink($sink, $result->toPsrResponse()->getBody());
            }
            if (isset($whenFailure) || $success || ! $result instanceof Response) {
                return $whenFailure ?? $result;
            }

            // A throwing condition rejects the chain; only throw() itself produces a value.
            if ($this->shouldThrow($result)) {
                try {
                    $result->throw($this->throwCallback);
                } catch (Exception $exception) {
                    return $exception;
                }
            }

            return $retry->attempts() > 1 && $this->retryThrow ? $result->toException() : $result;
        });
    }
}
