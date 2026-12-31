<?php

use Composer\InstalledVersions;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Jiannei\LaravelHttp\Client\Batch;
use Jiannei\LaravelHttp\Client\BatchInProgressException;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Events\ConnectionFailed;
use Jiannei\LaravelHttp\Client\Events\RequestSending;
use Jiannei\LaravelHttp\Client\Events\ResponseReceived;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\PendingRequest;
use Jiannei\LaravelHttp\Client\Pool;
use Jiannei\LaravelHttp\Client\Promises\FluentPromise;
use Jiannei\LaravelHttp\Client\Promises\LazyPromise;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\RequestException;
use Jiannei\LaravelHttp\Client\Response;
use Jiannei\LaravelHttp\Client\ResponseSequence;
use Jiannei\LaravelHttp\Client\StrayRequestException;
use Jiannei\LaravelHttp\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

// Also executed on stdin, with just the client and facade imports replaced.
require getcwd().'/vendor/autoload.php';

$case = $argv[1];
if ($case === 'environment') {
    echo json_encode([
        'php' => PHP_VERSION,
        'framework' => InstalledVersions::isInstalled('laravel/framework') ? Illuminate\Foundation\Application::VERSION : null,
        'packages' => InstalledVersions::getInstalledPackages(),
        'http' => array_map([InstalledVersions::class, 'getPrettyVersion'], [
            'guzzlehttp/guzzle', 'guzzlehttp/promises', 'guzzlehttp/psr7',
        ]),
        'factory' => Factory::class,
        'facade' => Http::class,
    ], JSON_THROW_ON_ERROR);

    return;
}

// Only the exact imported client namespace is interchangeable. In particular,
// never reduce arbitrary exception, event or promise classes to their basename.
function parityType($object)
{
    $class = get_class($object);
    $prefix = substr(Factory::class, 0, -strlen('Factory'));

    return strpos($class, $prefix) === 0 ? 'client:'.substr($class, strlen($prefix)) : $class;
}

function parityResponse(Response $response)
{
    return [
        'type' => parityType($response),
        'status' => $response->status(),
        'body' => $response->body(),
        'headers' => $response->headers(),
    ];
}

function parityError(Throwable $error)
{
    return [
        'type' => parityType($error),
        'code' => $error->getCode(),
        'message' => $error->getMessage(),
        'response' => $error instanceof RequestException ? parityResponse($error->response) : null,
    ];
}

function parityThrows($expected, callable $action)
{
    try {
        $action();
    } catch (Throwable $error) {
        if (! $error instanceof $expected) {
            throw $error;
        }

        return parityError($error);
    }

    throw new RuntimeException('Expected '.$expected);
}

function parityItem($value)
{
    return $value instanceof Throwable ? parityError($value) : parityResponse($value);
}

function parityRecords()
{
    $records = [];
    foreach (Http::recorded() as $key => $pair) {
        list($request, $response) = $pair;
        $records[$key] = [
            'type' => parityType($request),
            'method' => $request->method(),
            'url' => $request->url(),
            'headers' => $request->headers(),
            'body' => $request->body(),
            'response' => $response === null ? null : parityResponse($response),
        ];
    }

    return $records;
}

function parityBatchState(Batch $batch)
{
    return [
        'total' => $batch->totalRequests,
        'pending' => $batch->pendingRequests,
        'failed' => $batch->failedRequests,
        'processed' => $batch->processedRequests(),
        'finished' => $batch->finished(),
        'hasFailures' => $batch->hasFailures(),
    ];
}

$app = new Container;
Facade::setFacadeApplication($app);
$events = in_array($case, ['events', 'overlap-order', 'http-errors'], true) ? new Dispatcher($app) : null;
$app->bind(Factory::class, function () use ($events) {
    return new Factory($events);
});
Http::preventStrayRequests();
if (! Http::preventingStrayRequests() || Http::getFacadeRoot() !== $app->make(Factory::class)) {
    throw new RuntimeException('The facade and injected factory must share the stray request guard.');
}

// Even an accidentally unguarded request can only consume this local sentinel.
$transport = new MockHandler([new PsrResponse(200, [], 'transport')]);
$get = function ($url) use ($transport): Response {
    return Http::setHandler($transport)->get($url);
};
$url = 'https://api.test/users';
$trace = [];

if ($events !== null) {
    $events->listen(RequestSending::class, function (RequestSending $event) use (&$trace) {
        $trace[] = [parityType($event), $event->request->url(), $event->request->attributes()];
    });
    $events->listen(ResponseReceived::class, function (ResponseReceived $event) use (&$trace) {
        $trace[] = [parityType($event), $event->request->url(), $event->response->status()];
    });
    $events->listen(ConnectionFailed::class, function (ConnectionFailed $event) use (&$trace) {
        $trace[] = [parityType($event), $event->request->url(), parityError($event->exception)];
    });
}

switch ($case) {
    case 'signatures':
        $result = [];
        foreach ([
            Http::class, Factory::class, PendingRequest::class, Request::class, Response::class,
            RequestException::class, ConnectionException::class, StrayRequestException::class,
            Pool::class, Batch::class, BatchInProgressException::class, RequestSending::class,
            ResponseReceived::class, ConnectionFailed::class,
            ResponseSequence::class, LazyPromise::class, FluentPromise::class,
        ] as $class) {
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $parameters = [];
                foreach ($method->getParameters() as $parameter) {
                    $parameters[] = [
                        'name' => $parameter->getName(), 'variadic' => $parameter->isVariadic(),
                        'optional' => $parameter->isOptional(), 'reference' => $parameter->isPassedByReference(),
                        'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
                    ];
                }
                $result[$reflection->getShortName().'::'.$method->name] = [$method->isStatic(), $parameters];
            }
        }
        ksort($result);
        break;

    case 'example':
        $sequence = Http::fakeSequence()->pushStatus(503)->push(['user' => ['id' => 42]])->pushStatus(404);
        $fetch = function ($url) use ($transport): Response {
            return Http::acceptJson()->timeout(30)->withOptions(['connect_timeout' => 10])
                ->setHandler($transport)->retry(2, 0)->get($url)->throw();
        };
        $response = $fetch($url.'/42');
        try {
            $get('https://api.test/missing')->throw();
            throw new RuntimeException('Expected a request exception');
        } catch (RequestException $error) {
            $result = [
                'type' => parityType($response), 'data' => $response->json(), 'error' => parityError($error),
                'attempts' => $app->make(Factory::class)->recorded()->count(), 'empty' => $sequence->isEmpty(),
            ];
        }
        break;

    case 'refresh-token':
        // String-key unpacking exercises PHP 8 named arguments while keeping the fixture PHP 7 parseable.
        Http::fakeSequence(...['urlPattern' => 'api.test/*'])->pushStatus(401)->pushStatus(200);
        $client = Http::withToken('expired')->setHandler($transport);
        $response = $client->retry(...[
            'times' => 2,
            'sleepMilliseconds' => function ($attempt, RequestException $error) use (&$trace) {
                $trace[] = ['delay', $attempt, $error->response->status()];

                return 0;
            },
            'when' => function (RequestException $error, PendingRequest $pending, $method) use (&$trace, $client) {
                $trace[] = ['when', parityType($error), $error->response->status(), $pending === $client, $method];
                $pending->withToken('renewed');

                return $error->response->unauthorized();
            },
        ])->post($url, ['id' => 42]);
        $result = parityResponse($response);
        break;

    case 'retry-refused':
    case 'retry-callback-throws':
        $sequence = Http::fakeSequence()->pushStatus(403)->pushStatus(200);
        $when = function (RequestException $error, PendingRequest $pending, $method) use ($case, &$trace) {
            $trace[] = [parityType($error), $error->response->status(), parityType($pending), $method];
            if ($case === 'retry-callback-throws') {
                throw new LogicException('stop');
            }

            return false;
        };
        $expected = $case === 'retry-refused' ? RequestException::class : LogicException::class;
        $result = parityThrows($expected, function () use ($when, $transport, $url) {
            Http::retry(2, 0, $when)->setHandler($transport)->get($url);
        });
        $result['empty'] = $sequence->isEmpty();
        break;

    case 'retry-no-throw':
        Http::fakeSequence()->push('first', 503)->push('last', 503);
        $result = parityResponse(Http::retry(2, 0, null, false)->setHandler($transport)->get($url));
        break;

    case 'failed-request':
        $result = parityThrows(RequestException::class, function () {
            throw Http::failedRequest(['error' => 'invalid'], 422, ['X-Reason' => 'validation']);
        });
        break;

    case 'failed-connection':
    case 'connection-no-throw':
        Http::fake(['*' => Http::failedConnection()]);
        $result = parityThrows(ConnectionException::class, function () use ($case, $transport, $url) {
            $client = Http::setHandler($transport);
            if ($case === 'connection-no-throw') {
                $client->retry(...['times' => 2, 'throw' => false]);
            }
            $client->get($url);
        });
        $result['withoutResponse'] = Http::recorded(function (Request $request, $response) {
            return $response === null;
        })->count();
        break;

    case 'json':
        Http::fakeSequence()->push('{"user":{"id":42,"name":null},"users":[{"id":1},{"id":2}],"large":9223372036854775808}')
            ->push('false')->push('{');
        $response = $get($url);
        $collection = $response->collect('users');
        $result = [
            'id' => $response->json('user.id'),
            'missing' => $response->json('missing', 'n/a'),
            'null' => $response->json(...['key' => 'user.name', 'default' => 'n/a']),
            'wildcard' => $response->json('users.*.id'),
            'collection' => [parityType($collection), $collection->all()],
            'number' => $response->json('large'),
            'string' => $response->json(...['key' => 'large', 'flags' => JSON_BIGINT_AS_STRING]),
            'reset' => $response->json('large'),
            'scalar' => $get($url)->json(),
        ];
        $invalid = $get($url);
        $result['invalid'] = $invalid->json();
        $result['error'] = parityThrows(JsonException::class, function () use ($invalid) {
            $invalid->json(null, null, JSON_THROW_ON_ERROR);
        });
        break;

    case 'throw':
        Http::fake(['*' => Http::response(['error' => 'invalid input'], 422)]);
        $response = $get($url);
        $callbackError = null;
        try {
            $response->onError(function (Response $seen) use ($response, &$trace) {
                $trace[] = ['onError', $seen === $response];
            })->throw(function (Response $seen, RequestException $error) use ($response, &$callbackError, &$trace) {
                $trace[] = ['throw', $seen === $response, $error->response === $response];
                $callbackError = $error;
            });
            throw new RuntimeException('Expected a request exception');
        } catch (RequestException $error) {
            $trace[] = ['catch', $error === $callbackError];
            $result = parityError($error);
        }
        break;

    case 'throw-conditions':
        Http::fakeSequence()->pushStatus(200)->pushStatus(422)->pushStatus(503);
        $ok = $get($url);
        $bad = $get($url);
        $down = $get($url);
        $result = [
            'success' => $ok->throwIf(true)->throwUnless(false) === $ok,
            'ignored' => $bad->throwUnless(true)->throwIf(false)->throwIfServerError() === $bad,
            'ifStatus' => parityThrows(RequestException::class, function () use ($ok) {
                $ok->throwIfStatus(200);
            }),
            'unlessStatus' => parityThrows(RequestException::class, function () use ($ok) {
                $ok->throwUnlessStatus(201);
            }),
            'client' => parityThrows(RequestException::class, [$bad, 'throwIfClientError']),
            'server' => parityThrows(RequestException::class, [$down, 'throwIfServerError']),
        ];
        break;

    case 'exception-summary':
        Http::fake(['*' => Http::response(str_repeat('abc', 50), 422)]);
        $result = ['default' => $get($url)->toException()->getMessage()];
        RequestException::truncateAt(12);
        $result['global'] = $get($url)->toException()->getMessage();
        $result['local'] = parityThrows(RequestException::class, function () use ($transport, $url) {
            Http::truncateExceptionsAt(6)->setHandler($transport)->throw()->get($url);
        });
        $result['full'] = Http::dontTruncateExceptions()->setHandler($transport)->get($url)->toException()->getMessage();
        RequestException::truncate();
        $result['reset'] = $get($url)->toException()->getMessage();
        break;

    case 'exception-short-read':
        $stream = Utils::streamFor('abcdef');
        $stream->seek(1);
        $body = FnStream::decorate($stream, ['read' => function ($length) use ($stream, &$trace) {
            $trace[] = $length;
            if (count($trace) > 1) {
                throw new RuntimeException('Unexpected second read');
            }

            return $stream->read(min(2, $length));
        }]);
        $response = (new Response(new PsrResponse(503, [], $body)))->truncateExceptionsAt(4);
        $seen = null;
        try {
            $response->throw(function ($response, $error) use (&$seen) {
                $seen = $error;
            });
            throw new RuntimeException('Expected an HTTP exception');
        } catch (RequestException $error) {
            $result = [$error === $seen, $error->getMessage(), $stream->tell()];
        }
        break;

    case 'status-helpers':
        $result = [];
        foreach ([
            201 => 'created', 202 => 'accepted', 204 => 'noContent', 301 => 'movedPermanently',
            302 => 'found', 304 => 'notModified', 400 => 'badRequest', 401 => 'unauthorized',
            402 => 'paymentRequired', 403 => 'forbidden', 404 => 'notFound', 408 => 'requestTimeout',
            409 => 'conflict', 422 => 'unprocessableContent', 429 => 'tooManyRequests', 500 => 'serverError',
        ] as $status => $method) {
            $response = new Response(Http::psr7Response('', $status));
            $result[$method] = [$response->$method(), $response->successful(), $response->failed(), $response->redirect()];
        }
        $result['nonempty'] = (new Response(Http::psr7Response('body', 204)))->noContent();
        break;

    case 'timeouts':
        Http::fake();
        $observe = function (Request $request, array $options, PendingRequest $pending) use (&$trace) {
            $trace[] = [$options['timeout'], $options['connect_timeout'], $options['http_errors']];
        };
        $defaults = Http::createPendingRequest()->getOptions();
        $result = [$defaults['timeout'], $defaults['connect_timeout'], $defaults['http_errors']];
        Http::beforeSending($observe)->setHandler($transport)->get($url);
        Http::timeout(1.25)->connectTimeout(0.75)->beforeSending($observe)->setHandler($transport)->get($url);
        Http::timeout(2)->withOptions(['timeout' => 5, 'connect_timeout' => 3])->beforeSending($observe)
            ->setHandler($transport)->get($url);
        break;

    case 'base-url':
        Http::fake();
        $client = Http::baseUrl('https://base.test/v1')->setHandler($transport);
        $result = [parityResponse($client->get($url)), parityResponse($client->get('/users'))];
        break;

    case 'url-parameters':
        Http::fake();
        foreach ([
            'https://api.test{/id}' => ['id' => 0],
            'https://api.test/{+name}' => ['name' => 'a%2Fb'],
            'https://api.test/{name:1}' => ['name' => '中文'],
            '{+endpoint}/{name}{?tags*}' => ['endpoint' => 'https://api.test/v1', 'name' => 'a/b c', 'tags' => ['a', 'b']],
        ] as $template => $parameters) {
            Http::withUrlParameters($parameters)->withToken('test-token')->setHandler($transport)->get($template);
        }
        Http::withQueryParameters(['page' => 1, 'keep' => 'a b'])->setHandler($transport)->get($url, ['page' => 2]);
        $result = parityResponse(Http::withBody('{"id":42}')->setHandler($transport)->query($url));
        break;

    case 'headers':
        Http::fake();
        $headers = ['X-ID' => 'a', 'X-Keep' => 'yes'];
        $result = [];
        foreach ([
            'append' => Http::withHeaders($headers)->withHeaders(['X-ID' => 'b']),
            'replace' => Http::withHeaders($headers)->replaceHeaders(['X-ID' => 'b']),
            'options' => Http::withHeaders($headers)->withOptions(['headers' => ['X-ID' => 'b']]),
            'list' => Http::withHeader('X-ID', ['a', 'b'])->withOptions(['headers' => ['X-ID' => ['c']]]),
        ] as $operation => $client) {
            $result[$operation] = $client->getOptions()['headers'];
            $client->setHandler($transport)->get($url);
        }
        break;

    case 'lists':
        Http::fake();
        $defaults = ['ids' => [1, 2]];
        $data = ['ids' => [3]];
        Http::withOptions(['json' => $defaults])->setHandler($transport)->post($url, $data);
        Http::asForm()->withOptions(['form_params' => $defaults])->setHandler($transport)->post($url, $data);
        Http::withOptions(['query' => $defaults])->setHandler($transport)->get($url, $data);
        $result = Http::withOptions(['json' => $defaults])->withOptions(['json' => $data])->getOptions()['json'];
        break;

    case 'verb-payloads':
        Http::fake();
        foreach (['get', 'head', 'delete'] as $verb) {
            Http::attach('file', 'private-content', 'report.txt')->setHandler($transport)->$verb($url);
        }
        $sparse = [1 => 'a', 2 => 'b'];
        Http::setHandler($transport)->post($url, $sparse);
        Http::asForm()->setHandler($transport)->post($url, $sparse);
        Http::setHandler($transport)->post($url, ['nested' => $sparse]);
        $result = Http::recorded()->map(function ($pair) {
            return $pair[0]->data();
        })->all();
        break;

    case 'outgoing-data':
        Http::fake();
        $replace = function (RequestInterface $request) {
            $form = $request->getHeaderLine('Content-Type') === 'application/x-www-form-urlencoded';

            return $request->withBody(Utils::streamFor($form ? 'id=42' : '{"id":42}'));
        };
        Http::withBody('{"id":1}')->withRequestMiddleware($replace)->setHandler($transport)->post($url);
        Http::withRequestMiddleware($replace)->setHandler($transport)->post($url);
        Http::asForm()->withRequestMiddleware($replace)->setHandler($transport)->post($url);
        foreach (['42', 'false', '"hello"'] as $body) {
            Http::withBody($body)->setHandler($transport)->post($url);
        }
        $result = Http::recorded()->map(function ($pair) {
            return $pair[0]->data();
        })->all();
        break;

    case 'request-data':
        Http::fake();
        $defaults = ['ids' => [1, 2], 'tenant' => 9];
        $data = ['ids' => [3]];
        Http::withOptions(['json' => $defaults])->setHandler($transport)->post($url, $data);
        Http::asForm()->withOptions(['form_params' => $defaults])->setHandler($transport)->post($url, $data);
        Http::withQueryParameters($defaults)->setHandler($transport)->get($url, $data);
        Http::withQueryParameters($defaults)->setHandler($transport)->get($url);
        Http::withOptions(['json' => $defaults])->setHandler($transport)->post($url);
        Http::asForm()->withOptions(['form_params' => $defaults])->setHandler($transport)->post($url);
        Http::withOptions(['json' => $defaults])->setHandler($transport)->get($url);
        Http::withOptions(['json' => $defaults])->setHandler($transport)->delete($url);
        Http::withBody('{"id":42}')->setHandler($transport)->put($url);
        $result = Http::recorded()->map(function ($pair) {
            return $pair[0]->data();
        })->all();
        break;

    case 'fake-values':
        Http::fake([
            '*/text' => 'plain', '*/empty' => '', '*/status' => 202, '*/object' => ['id' => 42],
            '*/array' => Http::response([]), '*/low' => 99, '*/high' => 600,
        ]);
        $result = [];
        foreach (['text', 'empty', 'status', 'object', 'array'] as $path) {
            $result[$path] = parityResponse($get($url.'/'.$path));
        }
        foreach (['low', 'high'] as $path) {
            $result[$path] = parityThrows(InvalidArgumentException::class, function () use ($get, $url, $path) {
                $get($url.'/'.$path);
            });
        }
        break;

    case 'falsey-fakes':
        $fallback = Http::sequence()->pushStatus(201)->pushStatus(202)->pushStatus(204);
        $values = ['', '0', 0];
        Http::fake(['*/users' => function () use (&$values) {
            return array_shift($values);
        }, '*' => $fallback]);
        $result = [$get($url)->status(), $get($url)->status(), $get($url)->status(), $fallback->isEmpty()];
        break;

    case 'rebound-factory':
        $app->instance(Factory::class, new Factory);
        Http::preventStrayRequests()->fake([$url => 201]);
        $injected = $app->make(Factory::class);
        $result = [
            'shared' => Http::getFacadeRoot() === $injected,
            'guard' => $injected->preventingStrayRequests(),
            'hit' => $injected->setHandler($transport)->get($url)->status(),
            'miss' => parityThrows(StrayRequestException::class, function () use ($injected, $url, $transport) {
                $injected->setHandler($transport)->get($url.'/miss');
            }),
        ];
        break;

    case 'repeat-fake':
        Http::fake(['api.test/users' => Http::response('first')]);
        $result = ['first' => parityResponse($get($url)), 'before' => parityRecords()];
        Http::fake(['api.test/users' => Http::response('second')]);
        $result['reset'] = parityRecords();
        $result['second'] = parityResponse($get($url));
        break;

    case 'overlap':
        $fallback = Http::sequence()->pushStatus(418)->pushStatus(202);
        Http::fake(['api.test/users' => Http::response('specific'), '*' => $fallback]);
        $result = [
            'specific' => parityResponse($get($url)), 'afterFirst' => $fallback->isEmpty(),
            'fallback' => parityResponse($get($url.'/other')), 'afterSecond' => $fallback->isEmpty(),
        ];
        break;

    case 'overlap-order':
        $before = Http::sequence()->pushStatus(202);
        $after = Http::sequence()->pushStatus(203);
        if ($argv[2] === 'failedConnection') {
            $middle = Http::failedConnection('offline');
        } elseif ($argv[2] === 'pushFailedConnection') {
            $middle = Http::sequence()->pushFailedConnection('offline');
        } else {
            $middle = Http::sequence()->pushStatus(204);
        }
        Http::fake(['api.test/users' => 201, 'api.test/*' => $before, '*' => $middle, '*/users' => $after]);
        try {
            $result = ['returned' => parityResponse($get($url))];
        } catch (ConnectionException $error) {
            $result = ['threw' => parityError($error)];
        }
        $result['empty'] = [
            'before' => $before->isEmpty(),
            'middle' => $middle instanceof ResponseSequence ? $middle->isEmpty() : null,
            'after' => $after->isEmpty(),
        ];
        break;

    case 'pool-pending-fake':
        $pending = [];
        $peak = 0;
        Http::fake(function (Request $request) use (&$pending, &$peak, &$trace) {
            $key = basename($request->url());
            $trace[] = ['start', $key];
            // Waiting on one transfer completes all transfers already in flight.
            $pending[$key] = new Promise(function () use (&$pending, &$trace) {
                $ready = $pending;
                $pending = [];
                foreach ($ready as $key => $promise) {
                    $trace[] = ['resolve', $key];
                    $promise->resolve(new PsrResponse(200, [], $key));
                }
            });
            $peak = max($peak, count($pending));

            return $pending[$key];
        });
        $items = Http::pool(function (Pool $pool) use ($transport, $url) {
            foreach (['one', 'two', 'three'] as $key) {
                $pool->as($key)->setHandler($transport)->get($url.'/'.$key);
            }
        }, 2);
        $result = ['peak' => $peak, 'pending' => array_keys($pending), 'items' => array_map('parityItem', $items)];
        break;

    case 'empty-sequence':
        $sequence = $app->make(Factory::class)->fakeSequence(...['url' => 'api.test/*']);
        $result = parityThrows(OutOfBoundsException::class, function () use ($get, $url) {
            $get($url);
        });
        $sequence->whenEmpty(Http::response('fallback'));
        $result['fallback'] = parityResponse($get($url));
        break;

    case 'empty-url-array':
        // Grade C: the package deliberately treats this as JSON rather than a miss.
        Http::fake(['api.test/users' => []]);
        try {
            $result = parityResponse($get($url));
        } catch (StrayRequestException $error) {
            $result = parityError($error);
        }
        break;

    case 'guard':
        Http::fake([]);
        $miss = function () use ($get, $url) {
            $get($url);
        };
        $result = ['empty' => parityThrows(StrayRequestException::class, $miss)];
        foreach ([null, false] as $value) {
            Http::fake(function (Request $request) use ($value, &$trace) {
                $trace[] = [$request->url(), $value];

                return $value;
            });
            $result[] = parityThrows(StrayRequestException::class, $miss);
        }
        break;

    case 'allow-list':
        Http::record();
        Http::allowStrayRequests(['https://api.test/users/*']);
        $result = [
            'guarded' => Http::preventingStrayRequests(),
            'blocked' => parityThrows(StrayRequestException::class, function () use ($get) {
                $get('http://api.test/users/42');
            }),
            'allowed' => parityResponse($get($url.'/42')),
        ];
        Http::allowStrayRequests();
        $result['reset'] = Http::preventingStrayRequests();
        Http::preventStrayRequests();
        break;

    case 'redirect':
        Http::fake([
            '*/start' => Http::response('', 302, ['Location' => '/end']),
            '*/end' => Http::response('done', 202),
            '*/escape' => Http::response('', 302, ['Location' => 'https://other.test/miss']),
        ]);
        $result = ['followed' => parityResponse($get($url.'/start'))];
        $result['blocked'] = parityThrows(StrayRequestException::class, function () use ($get, $url) {
            $get($url.'/escape');
        });
        break;

    case 'global-options':
        Http::globalOptions(function () use (&$trace) {
            $trace[] = 'options';

            return ['headers' => ['X-Call' => count($trace)]];
        });
        Http::globalRequestMiddleware(function (RequestInterface $request) {
            return $request->withHeader('X-Global', 'yes');
        });
        Http::fake(['api.test/users' => Http::response('hit')]);
        $get($url);
        $result = parityThrows(StrayRequestException::class, function () use ($get, $url) {
            Http::withoutGlobalConfiguration(function () use ($get, $url) {
                $get($url);
                $get($url.'/miss');
            });
        });
        $get($url);
        break;

    case 'middleware':
        Http::fake(function (Request $request) use (&$trace) {
            $trace[] = ['fake', $request->header('X-Trace'), $request->attributes()];

            return Http::response('stub', 202);
        });
        Http::globalRequestMiddleware(function (RequestInterface $request) use (&$trace) {
            $trace[] = 'global-request';

            return $request->withHeader('X-Trace', 'global');
        });
        Http::globalResponseMiddleware(function (ResponseInterface $response) use (&$trace) {
            $trace[] = 'global-response';

            return $response->withAddedHeader('X-Trace', 'global');
        });
        $client = Http::withMiddleware(Middleware::mapRequest(function (RequestInterface $request) use (&$trace) {
            $trace[] = 'middleware';

            return $request->withAddedHeader('X-Trace', 'middleware');
        }))->withRequestMiddleware(function (RequestInterface $request) use (&$trace) {
            $trace[] = 'local-request';

            return $request->withAddedHeader('X-Trace', 'local');
        })->withResponseMiddleware(function (ResponseInterface $response) use (&$trace) {
            $trace[] = 'local-response';

            return $response->withHeader('X-Trace', 'local');
        })->withAttributes(['tenant' => 42])->setHandler($transport);
        $result = parityResponse($client->beforeSending(function (Request $request, array $options, PendingRequest $pending) use ($client, &$trace) {
            $trace[] = ['before', $pending === $client, $request->header('X-Trace')];

            return $request->toPsrRequest()->withAddedHeader('X-Trace', 'before');
        })->get($url));
        break;

    case 'http-errors':
        Http::fake($argv[2] === '503' ? [$url => Http::response('offline', 503)] : [
            $url => Http::response('first', 302, ['Location' => '/users/end']),
            $url.'/end' => Http::response('second', 302, ['Location' => '/users/last']),
        ]);
        $client = Http::setHandler($transport)->maxRedirects(1)
            ->beforeSending(function (Request $request, array $options) use (&$trace) {
                $trace[] = ['before', $request->url(), $options['http_errors']];
            })->afterResponse(function (Response $response) use (&$trace) {
                $trace[] = ['after', $response->status()];
            });
        if ($argv[3] !== 'default') {
            $client->withOptions(['http_errors' => true]);
        }
        if ($argv[3] === 'async') {
            $promise = $client->async()->get($url);
            $result = ['returned' => parityItem($promise->wait()), 'state' => $promise->getState()];
            break;
        }
        try {
            $result = ['returned' => parityResponse($client->get($url))];
        } catch (Exception $error) {
            $result = ['threw' => parityError($error)];
            $result['previous'] = $error->getPrevious() === null ? null : parityError($error->getPrevious());
        }
        break;

    case 'events':
        Http::fakeSequence()->pushStatus(503)->pushFailedConnection('offline')->pushStatus(200);
        $result = parityResponse(Http::withAttributes(['id' => 42])->setHandler($transport)
            ->beforeSending(function (Request $request) use (&$trace) {
                $trace[] = ['before', $request->url()];
            })->afterResponse(function (Response $response, Request $request) use (&$trace) {
                $trace[] = ['after', $request->url(), $response->status()];
            })->retry([0, 0], 0, function ($error, PendingRequest $pending, $method) use (&$trace) {
                $trace[] = ['when', parityType($error), $method];

                return true;
            })->get($url));
        break;

    case 'retry':
    case 'batch':
        $status = $argv[2];
        Http::fake(['*' => $status === 'connection' ? Http::failedConnection('offline') : Http::response('', (int) $status)]);
        if ($case === 'retry') {
            $client = Http::withoutRedirecting()->setHandler($transport);
            $when = function ($reason, PendingRequest $pending, $method) use (&$trace, $client) {
                $trace[] = [$reason === null ? null : parityType($reason), $pending === $client, $method];

                return true;
            };
            try {
                $response = $client->retry(2, 0, $when)->get($url);
                $result = parityResponse($response);
            } catch (RequestException $error) {
                $response = $error->response;
                $result = parityError($error);
            } catch (ConnectionException $error) {
                $response = null;
                $result = parityError($error);
            }
            $result['state'] = $response === null ? null : [$response->successful(), $response->failed()];
            break;
        }

        $batch = Http::batch(function (Batch $batch) use ($transport, $url) {
            $batch->as('item')->setHandler($transport)->withoutRedirecting()->get($url);
        })->before(function (Batch $batch) use (&$trace) {
            $trace[] = ['before', parityBatchState($batch)];
        })->progress(function (Batch $batch, $key, Response $response) use (&$trace) {
            $trace[] = ['progress', $key, parityResponse($response), parityBatchState($batch)];
        })->catch(function (Batch $batch, $key, $reason) use (&$trace) {
            $trace[] = ['catch', $key, parityItem($reason), parityBatchState($batch)];
        })->then(function (Batch $batch, array $items) use (&$trace) {
            $trace[] = ['then', array_keys($items), parityBatchState($batch)];
        })->finally(function (Batch $batch, array $items) use (&$trace) {
            $trace[] = ['finally', array_keys($items), parityBatchState($batch)];
        });
        $result = ['items' => array_map('parityItem', $batch->send()), 'state' => parityBatchState($batch)];
        break;

    case 'async-credentials':
        Http::fake();
        $client = Http::async()->setHandler($transport);
        $one = $client->withToken('first')->get('https://a.test/one');
        $two = $client->withToken('second')->get('https://b.test/two');
        $result = [parityResponse($one->wait()), parityResponse($two->wait())];
        break;

    case 'async':
        Http::fakeSequence()->pushStatus(503)->pushStatus(200);
        $client = Http::async()->setHandler($transport)->retry(2, 0);
        $promise = $client->get($url);
        $result = [
            'type' => parityType($promise), 'promise' => $promise instanceof PromiseInterface,
            'same' => $client->getPromise() === $promise, 'state' => $promise->getState(),
            'before' => Http::recorded()->count(),
        ];
        $promise->then(function (Response $response) use (&$trace) {
            $trace[] = ['then', $response->status()];

            return $response;
        });
        $result['wait'] = parityResponse($promise->wait());
        $result['after'] = $promise->getState();
        $result['built'] = parityType($client->getPromise());
        break;

    case 'async-throw-if':
    case 'async-throw-unless':
    case 'async-throw':
    case 'async-when-throws':
        Http::fake(['*' => Http::response('abcdefgh', 422)]);
        $result = [];
        // otherwise() mutates the fluent chain. Never attach it to the one testing wait().
        foreach (['original', 'handled'] as $chain) {
            $client = Http::async()->setHandler($transport);
            $condition = function (Response $response) use ($chain, &$trace) {
                $trace[] = [$chain, 'condition', $response->status()];
                throw new DomainException('condition');
            };
            if ($case === 'async-throw-if') {
                $client->throwIf($condition);
            } elseif ($case === 'async-throw-unless') {
                $client->throwUnless($condition);
            } elseif ($case === 'async-when-throws') {
                $client->retry(2, 0, function (RequestException $error) use ($chain, &$trace) {
                    $trace[] = [$chain, 'when', $error->response->status()];
                    throw new DomainException('when');
                });
            } else {
                $client->throw();
            }
            $promise = $client->get($url);
            if ($chain === 'handled') {
                $promise->otherwise(function ($error) use (&$trace) {
                    $trace[] = ['otherwise', parityError($error)];

                    return $error;
                });
            }
            $result[$chain] = ['before' => $promise->getState()];
            try {
                $result[$chain]['returned'] = parityItem($promise->wait());
            } catch (DomainException $error) {
                $result[$chain]['threw'] = parityError($error);
            }
            $result[$chain]['after'] = $promise->getState();
        }
        break;

    case 'async-retry-summary':
        $mode = $argv[2];
        Http::fake(['*' => Http::response('abcdefgh', $mode === '304' ? 304 : 422)]);
        $client = Http::async()->setHandler($transport)->withoutRedirecting();
        $reason = null;
        $snapshot = function ($error) use (&$reason) {
            return $error === null ? null : [
                'error' => parityError($error), 'sameException' => $error === $reason,
                'sameResponse' => $error->response === $reason->response,
            ];
        };
        $delay = function ($attempt, $error) use ($snapshot, &$trace) {
            $trace[] = ['delay', $attempt, $snapshot($error)];

            return 0;
        };
        $when = function ($error, PendingRequest $pending, $method) use ($client, $mode, &$reason, &$trace) {
            $reason = $error;
            $trace[] = ['when', $error === null ? null : parityError($error), $pending === $client, $method];
            if ($error !== null) {
                $error->response->truncateExceptionsAt(4);
            }

            return $mode !== 'refuse';
        };
        $promise = $client->retry(2, $delay, $when)->get($url);
        $result = ['value' => $snapshot($promise->wait()), 'state' => $promise->getState()];
        break;

    case 'async-retry':
        $status = $argv[2];
        Http::fake(['*' => $status === 'connection' ? Http::failedConnection('offline') : Http::response('', (int) $status)]);
        $client = Http::async()->setHandler($transport)->withoutRedirecting();
        $client->beforeSending(function (Request $request, array $options) use (&$trace) {
            $trace[] = ['send', $request->method(), $options['delay'] ?? null];
        });
        $client->retry([0], 0, function ($error, $pending, $method) use ($client, &$trace) {
            $trace[] = ['when', $error === null ? null : parityType($error), $pending === $client, $method];

            return true;
        });
        $value = $client->get($url)->wait();
        $result = $value === null ? null : parityItem($value);
        break;

    case 'async-chain':
        Http::fakeSequence()->pushStatus(503)->pushStatus(503);
        $promise = Http::async()->retry(2, 0, null, false)->setHandler($transport)->get($url);
        $promise->then(function (Response $response) use (&$trace) {
            $trace[] = parityResponse($response);
        });
        $result = ['wait' => $promise->wait(), 'state' => $promise->getState()];
        break;

    case 'request-conditions':
        Http::fake(['*' => Http::response('failure', 422)]);
        $client = Http::when(true, function (PendingRequest $pending) {
            return $pending->withHeader('X-Enabled', 1);
        })->unless(false)->withUserAgent(' My Client ')->maxRedirects(2)->setHandler($transport);
        $match = function (Response $response) use (&$trace) {
            $trace[] = $response->status();

            return $response->unprocessableContent();
        };
        $result = [
            'ignored' => parityResponse((clone $client)->throwUnless($match)->get($url)),
            'thrown' => parityThrows(RequestException::class, function () use ($client, $match, $url) {
                $client->throwIf($match)->get($url);
            }),
            'defaults' => Http::getOptions(),
        ];
        break;

    case 'async-build-failure':
    case 'pool-dispatch':
    case 'batch-dispatch':
        $mode = $argv[2] ?? null;
        $headers = ['X-Bad' => [['nested']]];
        Http::fake(function (Request $request) use ($url, $mode, &$trace) {
            $trace[] = ['fake', $request->url()];

            return $mode === 'connection' && $request->url() === $url.'/bad'
                ? Http::failedConnection('offline') : Http::response('ok', 201);
        });
        if ($case === 'async-build-failure') {
            $client = Http::async()->setHandler($transport)->withHeaders($headers);
            $promise = $client->get($url);
            $result = ['before' => $promise->getState()];
            try {
                $result['built'] = parityType($promise->buildPromise());
            } catch (InvalidArgumentException $error) {
                $result['threw'] = parityError($error);
            }
            $result['after'] = $promise->getState();
            $result['needsBuild'] = $promise->promiseNeedsBuilt();
            $result['same'] = $client->getPromise() === $promise;
            break;
        }

        $add = function ($group) use ($url, $transport, $headers, $mode, &$trace) {
            if ($mode === 'invalid-later') {
                $group->as('first')->setHandler($transport)->get($url.'/first');
            }
            $bad = $group->as('bad')->setHandler($transport);
            if ($mode === 'then') {
                $bad->get($url.'/bad')->then(function () use (&$trace) {
                    $trace[] = ['rejected'];
                    throw new InvalidArgumentException('then');
                });
            } elseif ($mode === 'connection') {
                $bad->get($url.'/bad');
            } else {
                $bad->withHeaders($headers)->get($url.'/bad');
            }
            $group->as('last')->setHandler($transport)->get($url.'/last');
        };
        $batch = null;
        if ($case === 'batch-dispatch') {
            $batch = Http::batch($add)->concurrency(1)->before(function () use (&$trace) {
                $trace[] = ['before'];
            })->progress(function (Batch $batch, $key, Response $response) use (&$trace) {
                $trace[] = ['progress', $key, $response->status()];
            })->catch(function (Batch $batch, $key, $error) use (&$trace) {
                $trace[] = ['catch', $key, parityError($error)];
            })->then(function (Batch $batch, array $items) use (&$trace) {
                $trace[] = ['then', array_keys($items)];
            })->finally(function (Batch $batch, array $items) use (&$trace) {
                $trace[] = ['finally', array_keys($items)];
            });
        }
        try {
            $items = $batch === null ? Http::pool($add, 1) : $batch->send();
            $result = ['items' => array_map('parityItem', $items)];
        } catch (InvalidArgumentException $error) {
            $result = ['threw' => parityError($error)];
        }
        if ($batch !== null) {
            $result['state'] = parityBatchState($batch);
        }
        break;

    case 'batch-rejected':
        Http::fake();
        $batch = Http::batch(function (Batch $batch) use ($url, $transport) {
            $batch->as('rejected')->setHandler($transport)->get($url)->then(function () {
                throw new ConnectionException('rejected');
            });
            $batch->as('ok')->setHandler($transport)->get($url);
        })->concurrency(1)->catch(function (Batch $batch, $key, $error) use (&$trace) {
            $trace[] = [$key, parityError($error), parityBatchState($batch)];
        });
        $result = ['items' => array_map('parityItem', $batch->send()), 'state' => parityBatchState($batch)];
        break;

    case 'pool':
    case 'pool-limited':
    case 'batch-mixed':
        Http::fake(['*/one' => Http::response('yes'), '*/two' => Http::failedConnection('offline'), '*/three' => 404]);
        $add = function ($group) use ($url, $transport) {
            $group->as('first')->setHandler($transport)->withHeader('X-Key', 'first')->get($url.'/one');
            $group->newRequest()->setHandler($transport)->get($url.'/two');
            $group->as('last')->setHandler($transport)->get($url.'/three');
        };
        if ($case === 'batch-mixed') {
            $batch = Http::batch($add)->concurrency(2)->before(function (Batch $batch) use (&$trace) {
                $trace[] = parityThrows(BatchInProgressException::class, function () use ($batch) {
                    $batch->as('late');
                });
            });
            $result = ['items' => array_map('parityItem', $batch->send()), 'state' => parityBatchState($batch)];
        } else {
            $pool = function (Pool $pool) use ($add) {
                $add($pool);
            };
            $items = $case === 'pool' ? Http::pool($pool) : Http::pool($pool, 1);
            $result = array_map('parityItem', $items);
        }
        break;

    default:
        throw new InvalidArgumentException('Unknown parity case: '.$case);
}

$output = [
    'result' => $result,
    'trace' => $trace,
    'records' => parityRecords(),
    'transportCalls' => 1 - count($transport),
];
// Associative JSON decoding in the parent must not turn accidental objects into arrays.
array_walk_recursive($output, function ($value) {
    if (is_object($value)) {
        throw new UnexpectedValueException('Unprojected object: '.get_class($value));
    }
});
echo json_encode($output, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
