<?php

namespace Jiannei\LaravelHttp\Tests\Unit;

use DomainException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\CancellationException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Defer\DeferredCallback;
use InvalidArgumentException;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Jiannei\LaravelHttp\Client\Batch;
use Jiannei\LaravelHttp\Client\BatchInProgressException;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Events\ResponseReceived;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\Pool;
use Jiannei\LaravelHttp\Client\Promises\FluentPromise;
use Jiannei\LaravelHttp\Client\Promises\LazyPromise;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\RequestException;
use Jiannei\LaravelHttp\Client\Response;
use LogicException;
use RuntimeException;

it('builds a fluent promise only once and replays chained callbacks in order', function () {
    $starts = 0;
    $promise = new LazyPromise(function () use (&$starts) {
        $starts++;

        return Create::rejectionFor(new RuntimeException('offline'));
    });

    $chain = $promise->otherwise(function (RuntimeException $e) {
        return $e->getMessage();
    })->then(function ($value) {
        return strtoupper($value);
    });

    expect($chain)->toBe($promise)
        ->and($promise)->toBeInstanceOf(PromiseInterface::class)
        ->and($promise->getState())->toBe(PromiseInterface::PENDING)
        ->and($promise->promiseNeedsBuilt())->toBeTrue()
        ->and($starts)->toBe(0);

    $built = $promise->buildPromise();
    expect($built)->toBeInstanceOf(FluentPromise::class)
        ->and($starts)->toBe(1)
        ->and($promise->promiseNeedsBuilt())->toBeFalse()
        ->and($promise->wait())->toBe('OFFLINE')
        ->and($promise->wait(false))->toBeNull()
        ->and($promise->getState())->toBe(PromiseInterface::FULFILLED)
        ->and($starts)->toBe(1);

    expect(function () use ($promise) {
        $promise->buildPromise();
    })->toThrow(RuntimeException::class, 'Promise already built');
});

it('prevents a reentrant wait from dispatching the same async POST twice', function () {
    $factory = $this->factory->fake();
    $post = $factory->async()->beforeSending(function () use ($factory) {
        // This synchronous wait runs the other request's callback during construction.
        $factory->get('https://api.test/lookup');
    })->post('https://api.test/once')->then(fn (Response $response) => $response->status());
    $other = $factory->async()->get('https://api.test/other')->then(fn () => $post->wait());
    $other->buildPromise();

    $result = $post->wait();
    expect($factory->recorded(fn (Request $request) => $request->method() === 'POST')->count())->toBe(1)
        ->and($result)->toBe(200)->and($post->wait())->toBe(200)
        ->and(fn () => $other->wait())->toThrow(LogicException::class, 'Promise is already being built');
});

it('allows another build after a reentrant build fails without losing queued callbacks', function () {
    $attempts = 0;
    $promise = new LazyPromise(function () use (&$promise, &$attempts) {
        if (++$attempts === 1) {
            return $promise->buildPromise();
        }

        return Create::promiseFor('ready');
    });
    $promise->then('strtoupper');

    expect(fn () => $promise->buildPromise())->toThrow(LogicException::class, 'Promise is already being built');
    expect($promise->promiseNeedsBuilt())->toBeTrue()
        ->and($promise->getState())->toBe(PromiseInterface::PENDING)
        ->and($promise->wait())->toBe('READY')
        ->and($attempts)->toBe(2);
});

it('does not start a request on cancellation and forwards cancellation on the built promise', function () {
    $lazy = new LazyPromise(function () {
        return new Promise;
    });

    expect(function () use ($lazy) {
        $lazy->cancel();
    })->toThrow(LogicException::class, 'Cannot cancel a lazy promise.');
    expect($lazy->promiseNeedsBuilt())->toBeTrue();

    $lazy->buildPromise()->cancel();
    expect($lazy->getState())->toBe(PromiseInterface::REJECTED)
        ->and($lazy->wait(false))->toBeNull();
    expect(function () use ($lazy) {
        $lazy->wait();
    })->toThrow(CancellationException::class);
});

it('keeps an async request lazy until wait and reuses its response', function () {
    $pending = $this->factory->preventStrayRequests()->fake()->async();
    $promise = $pending->get('https://api.test/one');
    $promise->then(function (Response $response) {
        return $response->status();
    });

    expect($pending->getPromise())->toBe($promise);
    $this->factory->assertNothingSent();
    expect($promise->wait())->toBe(200)->and($promise->wait())->toBe(200);
    expect($pending->getPromise())->toBeInstanceOf(FluentPromise::class);
    $this->factory->assertSentCount(1);
});

it('isolates lazy credentials, cookies, callbacks and response context across overlapping sends', function ($startFirst) {
    $events = new class
    {
        public $received = [];

        public function dispatch($event)
        {
            if ($event instanceof ResponseReceived) {
                $this->received[] = [$event->request->url(), $event->response->body()];
            }
        }
    };
    $a = 'https://a.test/one';
    $b = 'https://b.test/two';
    $sinks = [Utils::streamFor(''), Utils::streamFor('')];
    $pending = [];
    $after = $extra = [];
    $factory = (new Factory($events))->preventStrayRequests()->fake(function (Request $request) use (&$pending) {
        return $pending[$request->url()] = new Promise;
    });
    $client = $factory->async()->afterResponse(function ($response, $request) use (&$after) {
        $after[] = [$request->url(), (string) $response->effectiveUri(), $response->body()];
    });
    $one = $client->withCookies(['id' => 'one'], 'a.test')->withToken('A')->sink($sinks[0])->get($a);
    if ($startFirst) {
        $one->buildPromise();
    }
    $two = $client->withCookies(['id' => 'two'], 'b.test')->withToken('B')->sink($sinks[1])
        ->afterResponse(function ($response) use (&$extra) {
            $extra[] = $response->body();
        })->get($b);
    if (! $startFirst) {
        $one->buildPromise();
        expect($client->getPromise())->toBe($two);
    }
    $built = $two->buildPromise();
    $pending[$b]->resolve(Factory::psr7Response('two'));
    $second = $two->wait();
    $pending[$a]->resolve(Factory::psr7Response('one'));
    $first = $one->wait();

    expect($client->getPromise())->toBe($built)
        ->and($events->received)->toBe([[$b, 'two'], [$a, 'one']])
        ->and($after)->toBe([[$b, $b, 'two'], [$a, $a, 'one']])->and($extra)->toBe(['two'])
        ->and($first->cookies()->toArray()[0]['Value'])->toBe('one')
        ->and($second->cookies()->toArray()[0]['Value'])->toBe('two')
        ->and((string) $sinks[0])->toBe('one')->and((string) $sinks[1])->toBe('two');
    $factory->assertSentInOrder([
        fn ($r) => $r->url() === $b && $r->header('Authorization') === ['Bearer B'],
        fn ($r) => $r->url() === $a && $r->header('Authorization') === ['Bearer A'],
    ]);
})->with([true, false]);

it('keeps a configured cookie jar local to one async send but reuses it on retry', function () {
    $this->factory->fake([
        '*/one' => $this->factory->sequence()->push('', 401, ['Set-Cookie' => 'user=one; Path=/'])->push('one'),
        '*/two' => Factory::response('two', 200, ['Set-Cookie' => 'user=two; Path=/']),
    ]);
    $client = $this->factory->async()->retry(2)->withCookies(['seed' => 's'], 'api.test');
    $a = $client->get('https://api.test/one');
    $b = $client->get('https://api.test/two');
    $one = $a->wait();
    $two = $b->wait();
    expect($one->cookies())->not->toBe($two->cookies())
        ->and(array_column($one->cookies()->toArray(), 'Value'))->toBe(['s', 'one'])
        ->and(array_column($two->cookies()->toArray(), 'Value'))->toBe(['s', 'two']);
    $this->factory->assertSentInOrder([
        fn ($r) => $r->header('Cookie') === ['seed=s'],
        fn ($r) => strpos($r->header('Cookie')[0], 'user=one') !== false,
        fn ($r) => $r->header('Cookie') === ['seed=s'],
    ]);
});

it('keeps the original callback identity and applies its changes to the retry', function () {
    $url = 'https://api.test/item';
    $first = new MockHandler([Factory::psr7Response('', 503), Factory::psr7Response('stale')]);
    $backup = new MockHandler([Factory::psr7Response('backup')]);
    $client = $this->factory->record()->allowStrayRequests([$url])->async()->setHandler($first)
        ->withCookies(['session' => 'expired'], 'api.test');
    $result = $client->beforeSending(function ($request, $options, $pending) use ($client) {
        expect($pending)->toBe($client);
    })->retry(2, 0, function ($error, $pending) use ($client, $backup) {
        expect($pending)->toBe($client);
        $pending->setHandler($backup)->withAttributes(['retry' => true])->withCookies(['session' => 'new'], 'api.test');

        return true;
    })->get($url)->wait();
    expect($result->body())->toBe('backup')->and(count($first))->toBe(1)->and(count($backup))->toBe(0)
        ->and($this->factory->recorded()->last()[0]->attributes())->toBe(['retry' => true])
        ->and($backup->getLastRequest()->getHeaderLine('Cookie'))->toBe('session=new');
});

it('freezes cookie values even when the source jar is changed before wait', function () {
    $client = $this->factory->fake()->async()->withCookies(['seed' => 'old'], 'api.test');
    $promise = $client->get('https://api.test/one');
    $client->getOptions()['cookies']->getCookieByName('seed')->setValue('new');
    $promise->wait();
    $client->get('https://api.test/two')->wait();
    $this->factory->assertSentInOrder([
        fn ($r) => $r->header('Cookie') === ['seed=old'],
        fn ($r) => $r->header('Cookie') === ['seed=new'],
    ]);
});

it('does not copy a later handler or attributes into the retry from an unchanged options array', function () {
    $url = 'https://api.test/item';
    $first = new MockHandler([Factory::psr7Response('', 503), Factory::psr7Response('original')]);
    $next = new MockHandler([Factory::psr7Response('next')]);
    $client = $this->factory->record()->allowStrayRequests([$url])->async()->setHandler($first);
    $promise = $client->retry(2, 0, function ($error, $pending) {
        $pending->withAttributes(['retry' => true]);

        return true;
    })->get($url);
    $client->setHandler($next)->withAttributes(['later' => true]);
    expect($promise->wait()->body())->toBe('original')->and(count($next))->toBe(1)
        ->and($this->factory->recorded()->last()[0]->attributes())->toBe(['retry' => true]);
    expect($client->get($url)->wait()->body())->toBe('next')
        ->and($this->factory->recorded()->last()[0]->attributes())->toBe(['later' => true]);
});

it('refreshes only the credentials of the request being retried', function () {
    $a = 'https://a.test/one';
    $b = 'https://b.test/two';
    $first = new MockHandler([Factory::psr7Response('', 401), Factory::psr7Response('first')]);
    $second = new MockHandler([Factory::psr7Response('second')]);
    $client = $this->factory->record()->allowStrayRequests([$a, $b])->async()->retry(2, 0, function ($error, $pending) {
        $pending->withToken('refreshed');

        return true;
    });
    $one = $client->withToken('A')->setHandler($first)->get($a);
    $two = $client->withToken('B')->setHandler($second)->get($b);
    expect($one->wait()->body())->toBe('first')->and($two->wait()->body())->toBe('second')
        ->and($client->getOptions()['headers']['Authorization'])->toBe('Bearer B');
    $this->factory->assertSentInOrder([
        fn ($r) => $r->url() === $a && $r->header('Authorization') === ['Bearer A'],
        fn ($r) => $r->url() === $a && $r->header('Authorization') === ['Bearer refreshed'],
        fn ($r) => $r->url() === $b && $r->header('Authorization') === ['Bearer B'],
    ]);
});

it('freezes configuration before wait even without a second send', function () {
    $client = $this->factory->fake()->async()->withToken('first')->withAttributes(['id' => 1]);
    $promise = $client->get('https://api.test/one');
    $client->withToken('second')->withAttributes(['id' => 2]);
    $promise->wait();
    $this->factory->assertSent(fn ($r) => $r->header('Authorization') === ['Bearer first'] && $r->attributes() === ['id' => 1]);
});

it('does not turn a request construction failure into a successful batch', function ($batch) {
    $this->factory->fake();
    $register = function ($requests) {
        $requests->get('https://api.test/first');
        $requests->withHeader('X-Invalid', [['nested']])->get('https://api.test/invalid');
        $requests->get('https://api.test/last');
    };
    $send = fn () => $batch ? $this->factory->batch($register)->concurrency(1)->send() : $this->factory->pool($register, 1);
    expect($send)->toThrow(InvalidArgumentException::class, 'HTTP header values');
    $this->factory->assertSentCount(1);
})->with([true, false]);

it('ignores queued settlements from an aborted batch when sending it again', function ($rejected) {
    $factory = $this->factory->fake(['*/old' => 500, '*' => 200]);
    $events = [];
    $batch = $factory->batch(function (Batch $batch) use ($rejected) {
        $old = $batch->as('first')->get('https://api.test/old');
        if ($rejected) {
            $old->then(fn (Response $response) => $response->throw());
        }
        // EachPromise will queue this settlement before the second request fails to build.
        $old->wait(false);
        $batch->as('second')->withHeader('X-Invalid', [['nested']])->get('https://api.test/invalid');
    })->concurrency(2)->progress(function (Batch $batch, $key) use (&$events) {
        $events[] = 'progress '.$key;
    })->catch(function (Batch $batch, $key) use (&$events) {
        $events[] = 'catch '.$key;
    })->then(function () use (&$events) {
        $events[] = 'then';
    })->finally(function () use (&$events) {
        $events[] = 'finally';
    });

    $other = $factory->async()->get('https://api.test/other')->then(fn (Response $response) => $response->status());
    $other->buildPromise();
    expect(fn () => $batch->send())->toThrow(InvalidArgumentException::class, 'HTTP header values');
    expect($events)->toBe([])->and($batch->finished())->toBeFalse()
        ->and($other->getState())->toBe(PromiseInterface::PENDING);

    $batch->as('first')->get('https://api.test/first');
    $batch->as('second')->get('https://api.test/second');
    $results = $batch->send();

    expect($events)->toBe(['progress first', 'progress second', 'then', 'finally'])
        ->and(array_keys($results))->toBe(['first', 'second'])
        ->and($batch->pendingRequests)->toBe(0)
        ->and($batch->processedRequests())->toBe(2)
        ->and($batch->failedRequests)->toBe(0)
        ->and($batch->finished())->toBeTrue()
        ->and($other->wait())->toBe(200);
})->with([false, true]);

it('rejects a throwing async condition instead of fulfilling with the error', function ($method) {
    $this->factory->fake(['*' => 422]);
    $promise = $this->factory->async()->{$method}(function () {
        throw new DomainException('condition');
    })->get('https://api.test/error');
    expect(fn () => $promise->wait())->toThrow(DomainException::class, 'condition');
    expect($promise->getState())->toBe(PromiseInterface::REJECTED);
})->with(['throwIf', 'throwUnless']);

it('refreshes error summaries after the retry condition for both delay and completion', function () {
    $this->factory->fake(['*' => Factory::response('abcdefgh', 422)]);
    $seen = [];
    $result = $this->factory->async()->retry(2, function ($attempt, $error) use (&$seen) {
        $seen[] = $error;

        return 0;
    }, function ($error) use (&$seen) {
        $seen[] = $error;
        $error->response->truncateExceptionsAt(4);

        return true;
    })->get('https://api.test/error')->wait();
    expect($seen)->toHaveCount(3)->and($seen[1])->not->toBe($seen[0])->and($result)->not->toBe($seen[2])
        ->and($seen[1]->getMessage())->toContain('abcd (truncated...)')
        ->and($result->getMessage())->toContain('abcd (truncated...)');
});

it('keeps independent pool options, HTTP send, failures and retries under their own keys', function () {
    $this->factory->preventStrayRequests()->fake([
        'api.test/created' => Factory::response('created', 201),
        'api.test/missing' => Factory::response('', 404),
        'api.test/offline' => Factory::failedConnection('offline'),
        'api.test/retry' => $this->factory->sequence()->pushStatus(503)->pushStatus(204),
    ]);

    $results = $this->factory->withHeaders(['X-Outer' => 'outer'])->pool(function (Pool $pool) {
        $pool->as('created')->withHeaders(['X-Item' => 'one'])->post('https://api.test/created');
        $pool->send('GET', 'https://api.test/missing');
        $pool->as('offline')->get('https://api.test/offline');
        $pool->retry(2, 0)->get('https://api.test/retry');
    }, 2);

    expect($results)->toHaveCount(4)
        ->and($results['created']->status())->toBe(201)
        ->and($results[0]->status())->toBe(404)
        ->and($results['offline'])->toBeInstanceOf(ConnectionException::class)
        ->and($results[1]->status())->toBe(204);

    // Async connection failures have no response and do not enter the recorder.
        $this->factory->assertSentCount(4);
    $this->factory->assertSent(function (Request $request) {
        return $request->method() === 'POST' && $request->hasHeader('X-Item', 'one');
    });
    $this->factory->assertNotSent(function (Request $request) {
        return $request->hasHeader('X-Outer') || ($request->method() === 'GET' && $request->hasHeader('X-Item'));
    });
});

it('limits in-flight transfers and preserves the appropriate order after reverse completion', function ($batch, $limit, $expectedPeak) {
    $pending = $progress = [];
    $peak = 0;
    $this->factory->preventStrayRequests()->fake(function (Request $request) use (&$pending, &$peak) {
        $path = basename($request->url());
        // Waiting on any transfer drives the shared transport, just like curl_multi.
        $pending[$path] = new Promise(function () use (&$pending) {
            $ready = array_reverse($pending, true);
            $pending = [];
            foreach ($ready as $path => $promise) {
                $promise->resolve(Factory::psr7Response($path));
            }
        });
        $peak = max($peak, count($pending));

        return $pending[$path];
    });

    $register = function ($requests) use (&$peak) {
        $requests->as('z')->get('https://api.test/one');
        $requests->get('https://api.test/two');
        $requests->as('a')->get('https://api.test/three');
        $requests->newRequest()->get('https://api.test/four');
        expect($peak)->toBe(0);
    };

    if ($batch) {
        $results = $this->factory->batch($register)->concurrency($limit)
            ->progress(function (Batch $batch, $key) use (&$progress) {
                $progress[] = $key;
            })->send();
        expect($progress)->toBe($limit === 1 ? ['z', 0, 'a', 1] : [0, 'z', 1, 'a']);
    } else {
        $results = $this->factory->pool($register, $limit);
    }

    $expected = ['z' => 'one', 0 => 'two', 'a' => 'three', 1 => 'four'];
    if (! $batch && $limit !== null) {
        $expected = $limit === 2 ? [0 => 'two', 'z' => 'one', 1 => 'four', 'a' => 'three'] : array_reverse($expected, true);
    }
    expect($peak)->toBe($expectedPeak)
        ->and($pending)->toBe([])
        ->and(array_map(function (Response $response) {
            return $response->body();
        }, $results))->toBe($expected);
})->with([
    'unlimited pool' => [false, 0, 4],
    'null pool limit' => [false, null, 4],
    'bounded pool' => [false, 2, 2],
    'bounded batch' => [true, 2, 2],
    'serial batch' => [true, 1, 1],
]);

it('distinguishes a rejected pool chain from a fulfilled connection error when concurrency is null', function () {
    $this->factory->preventStrayRequests()->fake();
    $add = function (Pool $pool) {
        $pool->as('item')->get('https://api.test/item')->then(function () {
            throw new RuntimeException('callback failed');
        });
    };
    expect($this->factory->pool($add)['item'])->toBeInstanceOf(RuntimeException::class)
        ->and(fn () => $this->factory->pool($add, null))->toThrow(RuntimeException::class, 'callback failed');
    $this->factory->assertSentCount(2);
});

it('processes 304 without progress or failure and runs then before finally', function () {
    $this->factory->preventStrayRequests()->fakeSequence()->pushStatus(204)->pushStatus(304);
    $events = [];
    $batch = $this->factory->batch(function (Batch $batch) {
        $batch->as('ok')->get('https://api.test/ok');
        $batch->withoutRedirecting()->get('https://api.test/cached');
    })->concurrency(1)->before(function (Batch $batch) use (&$events) {
        $events[] = ['before', $batch->pendingRequests];
    })->progress(function (Batch $batch, $key, Response $response) use (&$events) {
        $events[] = ['progress', $key, $response->status(), $batch->processedRequests()];
    })->catch(function () use (&$events) {
        $events[] = ['catch'];
    })->then(function (Batch $batch, array $results) use (&$events) {
        $events[] = ['then', $results[0]->status(), $batch->pendingRequests];
    })->finally(function (Batch $batch, array $results) use (&$events) {
        $events[] = ['finally', array_keys($results), $batch->finished()];
    });

    $this->factory->assertNothingSent();
    expect($batch->totalRequests)->toBe(2)->and($batch->finished())->toBeFalse();
    $batch->send();

    expect($events)->toBe([
        ['before', 2],
        ['progress', 'ok', 204, 1],
        ['then', 304, 0],
        ['finally', ['ok', 0], false],
    ])->and($batch->failedRequests)->toBe(0)
        ->and($batch->hasFailures())->toBeFalse()
        ->and($batch->processedRequests())->toBe(2)
        ->and($batch->finished())->toBeTrue();
});

it('counts failed responses, exceptions and rejections once and skips then', function () {
    $this->factory->preventStrayRequests()->fakeSequence()
        ->pushStatus(422)->pushStatus(503)->pushFailedConnection()->pushStatus(200)->pushStatus(201);
    $caught = $events = [];
    $batch = $this->factory->batch(function (Batch $batch) {
        $batch->get('https://api.test/invalid');
        $batch->as('error')->throw()->get('https://api.test/error');
        $batch->as('offline')->get('https://api.test/offline');
        $batch->as('rejected')->get('https://api.test/rejected')->then(function () {
            throw new ConnectionException('rejected');
        });
        $batch->get('https://api.test/created');
    })->concurrency(1)->catch(function (Batch $batch, $key, $reason) use (&$caught) {
        $caught[$key] = $reason;
        expect($batch->failedRequests)->toBe(count($caught));
    })->then(function () use (&$events) {
        $events[] = 'then';
    })->finally(function (Batch $batch, array $results) use (&$events) {
        $events[] = ['finally', $batch->pendingRequests, count($results)];
    });

    $results = $batch->send();
    expect(array_keys($caught))->toBe([0, 'error', 'offline', 'rejected'])
        ->and(array_slice($caught, 0, 3, true))->toBe(array_slice($results, 0, 3, true))
        ->and($results[0]->status())->toBe(422)
        ->and($results['error'])->toBeInstanceOf(RequestException::class)
        ->and($results['offline'])->toBeInstanceOf(ConnectionException::class)
        ->and($caught['rejected']->getMessage())->toBe('rejected')
                ->and($results)->not->toHaveKey('rejected')
        ->and($results[1]->status())->toBe(201)
        ->and($events)->toBe([['finally', 0, 4]])
        ->and($batch->failedRequests)->toBe(4)
        ->and($batch->processedRequests())->toBe(5)
        ->and($batch->hasFailures())->toBeTrue();
});

it('rejects additions while the batch is dispatching', function () {
    $this->factory->preventStrayRequests()->fake()->batch(function (Batch $batch) {
        $batch->get('https://api.test/one');
    })->progress(function (Batch $batch) {
        $batch->as('late');
    })->send();
})->throws(BatchInProgressException::class);

it('handles empty groups without a factory', function () {
    $batch = new Batch;
    expect((new Pool)->wait())->toBe([])
        ->and($batch->send())->toBe([])
        ->and($batch->processedRequests())->toBe(0)
        ->and($batch->finished())->toBeTrue();
});

it('defers until the framework invokes the callback or fails explicitly without a queue', function () {
    $batch = new Batch;
    if (! function_exists('app') || ! function_exists('Illuminate\\Support\\defer')
        || ! app()->bound(DeferredCallbackCollection::class)) {
        expect(function () use ($batch) {
            $batch->defer();
        })->toThrow(LogicException::class, 'Deferring HTTP batches');
        expect($batch->finished())->toBeFalse();

        return;
    }

    $callback = $batch->defer();
    expect($callback)->toBeInstanceOf(DeferredCallback::class)
        ->and($batch->finished())->toBeFalse();
    app(DeferredCallbackCollection::class)->forget($callback->name);
    $callback();
    expect($batch->finished())->toBeTrue();
});
