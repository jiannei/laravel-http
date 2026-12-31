<?php

namespace Jiannei\LaravelHttp\Tests\Unit;

use Composer\InstalledVersions;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\UriTemplate\UriTemplate;
use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Events\RequestSending;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\PendingRequest;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\RequestException;
use Jiannei\LaravelHttp\Client\Response;
use Jiannei\LaravelHttp\Client\StrayRequestException;
use JsonSerializable;
use LogicException;
use RuntimeException;

beforeEach(function () {
    $this->factory->preventStrayRequests();
    $this->url = 'https://api.test/users';
});

it('keeps ordinary absolute and relative URLs independent of template support', function () {
    $client = $this->factory->fake()->baseUrl('https://base.test/v1/')->withUrlParameters(['id' => 0]);
    $client->get($this->url);
    $client->get('/relative');
    $this->factory->assertSentInOrder([$this->url, 'https://base.test/v1/relative']);
});

it('expands URL templates only with a verified provider before sending credentials', function ($template, $parameters, $expected) {
    $dispatcher = new class
    {
        public $events = [];

        public function dispatch($event)
        {
            $this->events[] = get_class($event);
        }
    };
    $transport = new MockHandler([new PsrResponse]);
    $fakeCalls = 0;
    $factory = (new Factory($dispatcher))->preventStrayRequests()->allowStrayRequests([$expected]);
    $factory->fake(function () use (&$fakeCalls) {
        $fakeCalls++;
    });
    $client = $factory->setHandler($transport)->withToken('test-token')
        ->withUrlParameters($parameters)->withUrlParameters(['tags' => ['a', 'b']]);

    $version = class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('guzzlehttp/uri-template')
        ? InstalledVersions::getPrettyVersion('guzzlehttp/uri-template') : null;
    if (! preg_match('/^v?2\./', (string) $version) || ! class_exists(UriTemplate::class)) {
        expect(fn () => $client->get($template))->toThrow(LogicException::class, 'guzzlehttp/uri-template');
        expect($dispatcher->events)->toBe([])->and($fakeCalls)->toBe(0)->and(count($transport))->toBe(1);
        $factory->assertNothingSent();

        return;
    }

    $client->get($template);
    $request = $transport->getLastRequest();
    expect($dispatcher->events)->toContain(RequestSending::class)
        ->and($fakeCalls)->toBe(1)->and(count($transport))->toBe(0)
        ->and($request->getUri()->getHost())->toBe('api.test')
        ->and((string) $request->getUri())->toBe($expected)
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-token');
    $factory->assertSentInOrder([$expected]);
})->with([
    ['https://api.test{/id}', ['id' => 0], 'https://api.test/0'],
    ['https://api.test/{+name}', ['name' => 'a%2Fb'], 'https://api.test/a%2Fb'],
    ['https://api.test/{name:1}', ['name' => '中文'], 'https://api.test/%E4%B8%AD'],
    ['{+endpoint}/{name}{?tags*}', ['endpoint' => 'https://api.test/v1', 'name' => 'a/b c'], 'https://api.test/v1/a%2Fb%20c?tags=a&tags=b'],
]);

it('distinguishes header appending, replacement, options and per-verb query parameters', function () {
    $client = $this->factory->fake()->withHeader('X-ID', 'a')->withHeaders(['X-ID' => 'b', 'X-Keep' => 'yes']);
    expect($client->getOptions()['headers']['X-ID'])->toBe(['a', 'b']);
    $client->withOptions(['headers' => ['X-ID' => ['c']]]);
    expect($client->getOptions()['headers']['X-ID'])->toBe(['c', 'b', 'c']);
    $client->replaceHeaders(['X-ID' => 'final'])->withUserAgent(' Agent ')
        ->withQueryParameters(['page' => 1, 'sort' => 'created at'])->get($this->url, ['page' => 2]);
    $request = $this->factory->recorded()->first()[0];
    expect($request->header('X-ID'))->toBe(['final'])
        ->and($request->hasHeaders(['X-Keep' => 'yes', 'User-Agent' => 'Agent']))->toBeTrue()
        ->and($request->url())->toBe($this->url.'?page=2&sort=created%20at');
});

it('applies fractional timeouts, redirect options and NTLM without leaking old credentials', function () {
    $client = new PendingRequest;
    expect($client->getOptions())->toMatchArray(['timeout' => 30, 'connect_timeout' => 10, 'http_errors' => false]);
    $client->when(fn ($pending) => $pending === $client, fn ($pending) => $pending->timeout(1.25))
        ->unless(false)->connectTimeout(0.5)->when(false)->withoutVerifying()
        ->when(0, fn () => false, fn ($pending, $value) => $pending->maxRedirects($value + 2))
        ->withToken('stale')->withNtlmAuth('name', 'password');
    $options = $client->getOptions();
    expect($options['auth'])->toBe(['name', 'password', 'ntlm'])
        ->and($options['headers'])->not->toHaveKey('Authorization')
        ->and($options['allow_redirects'])->toBe(['max' => 2])
        ->and($options['timeout'])->toBe(1.25)
        ->and($options['connect_timeout'])->toBe(0.5)
        ->and($options)->not->toHaveKey('verify')
        ->and($client->withBasicAuth('x', 'y')->getOptions()['auth'])->toBe(['x', 'y'])
        ->and($client->when()->isAllowedRequestUrl($this->url)->withHeader('X-Test', 1))->toBe($client)
        ->and($client->unless(true, fn () => false))->toBe($client)
        ->and($client->when(42, fn ($pending, $value) => $value))->toBe(42);
});

it('prefers JSON serialization for JSON and Arrayable for forms and supports the QUERY verb', function () {
    $payload = new class implements JsonSerializable, Arrayable
    {
        public function jsonSerialize(): array
        {
            return ['source' => 'json'];
        }

        public function toArray(): array
        {
            return ['source' => 'array'];
        }
    };
    $this->factory->fake()->query($this->url, $payload);
    $this->factory->asForm()->patch($this->url, $payload);
    $this->factory->withBody('{"value":42}')->put($this->url);
    [[$json], [$form], [$raw]] = $this->factory->recorded()->all();
    expect($json->method())->toBe('QUERY')->and($json->body())->toBe('{"source":"json"}')
        ->and($json['source'])->toBe('json')->and($form->body())->toBe('source=array')
        ->and($raw->isJson())->toBeTrue()->and($raw['value'])->toBe(42);
});

it('preserves named files, custom headers and zero-length data when attaching multiple parts', function () {
    $this->factory->fake()->attach([
        ['one', '', 'empty.txt'], ['two', '0', 'zero.txt', ['X-Id' => 42]],
    ])->post($this->url, ['title' => 'example']);
    $request = $this->factory->recorded()->first()[0];
    expect($request->hasFile('one', '', 'empty.txt'))->toBeTrue()
        ->and($request->hasFile('two', '0', 'zero.txt'))->toBeTrue()
        ->and($request->body())->toContain('X-Id: 42')->toContain('example');
});

it('discards pending attachments on verbs without a payload', function (string $verb) {
    $client = $this->factory->fake()->attach('file', 'private-content', 'report.txt');
    $client->{$verb}($this->url);
    $client->post($this->url, ['field' => 'next']);

    [[$first], [$next]] = $this->factory->recorded()->all();
    expect($first->isMultipart())->toBeFalse()->and($first->body())->toBe('')
        ->and($first->data())->toBe([])->and($next->body())->not->toContain('private-content');
})->with(['get', 'head', 'delete']);

it('reindexes only top-level numeric payload keys before merging verb options', function () {
    $this->factory->fake();
    $input = array_filter([null, 'a', 'b']);
    $this->factory->post($this->url, $input);
    $this->factory->asForm()->post($this->url, $input);
    $this->factory->post($this->url, ['nested' => $input]);

    [[$json], [$form], [$nested]] = $this->factory->recorded()->all();
    expect($json->body())->toBe('["a","b"]')->and($json->data())->toBe(['a', 'b'])
        ->and($form->body())->toBe('0=a&1=b')->and($form->data())->toBe(['a', 'b'])
        ->and($nested->body())->toBe('{"nested":{"1":"a","2":"b"}}');
});

it('decodes the final middleware body for raw or empty request data', function ($type, $original, $body, $expected) {
    $client = $this->factory->fake()->withRequestMiddleware(fn ($request) => $request->withBody(Utils::streamFor($body)));
    if ($original !== null) {
        $client->withBody($original, $type);
    } elseif ($type === 'application/x-www-form-urlencoded') {
        $client->asForm();
    }
    $client->post($this->url);

    $this->factory->assertSent(fn (Request $r) => $r->body() === $body && $r->data() === $expected);
})->with([
    ['application/json', '{"id":1}', '{"id":42}', ['id' => 42]],
    ['application/json', null, '{"id":42}', ['id' => 42]],
    ['application/x-www-form-urlencoded', 'id=1', 'id=42', ['id' => '42']],
    ['application/x-www-form-urlencoded', null, 'id=42', ['id' => '42']],
]);

it('retains scalar JSON values in raw request assertions', function ($json, $value) {
    $this->factory->fake()->withBody($json)->post($this->url);
    expect($this->factory->recorded()->first()[0]->data())->toBe($value);
})->with([['42', 42], ['false', false], ['"hello"', 'hello']]);

it('does not consume a non-seekable upload while inspecting request data', function () {
    $source = Utils::streamFor('{"id":42}');
    $this->factory->fake()->withBody(new NoSeekStream($source))->beforeSending(function ($request) {
        expect($request->data())->toBe([]);
    })->post($this->url);
    expect($source->tell())->toBe(0);
});

it('restores the upload offset after a beforeSending assertion', function () {
    $source = Utils::streamFor('{"id":42}');
    $source->seek(2);
    $this->factory->fake()->withBody($source)->beforeSending(function ($request) use ($source) {
        $offset = $source->tell();
        expect($request->data())->toBe(['id' => 42])->and($source->tell())->toBe($offset);
    })->post($this->url);
});

it('only disables early stream resolution for downloads with multiple attempts', function () {
    $streaming = [];
    $handler = function ($request, $options) use (&$streaming) {
        $streaming[] = $options['stream'];

        return Factory::response('ok');
    };
    $client = $this->factory->allowStrayRequests([$this->url])->setHandler($handler)->withOptions(['stream' => true]);
    $client->retry(2)->get($this->url);
    $client->sink(Utils::streamFor(''))->retry(1)->get($this->url);
    $client->retry(2)->get($this->url);
    expect($streaming)->toBe([true, true, false])->and($client->getOptions()['stream'])->toBeTrue();
});

it('normalizes scalar headers and rejects bad input before a fake or transport can run', function () {
    $this->factory->fake()->withHeaders(['X-Values' => [null, true, false, INF, -INF, NAN], 'X-Empty' => []])->get($this->url);
    $request = $this->factory->recorded()->first()[0];
    expect($request->header('X-Values'))->toBe(['', '1', '', 'INF', '-INF', 'NAN'])
        ->and($request->header('X-Empty'))->toBe([''])
        ->and(fn () => $this->factory->withBody(['bad']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->factory->withHeader('X-Bad', [['nested']])->get($this->url))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->factory->attach('file', '0', null, ['X-Bad' => ['a']])->post($this->url))
        ->toThrow(InvalidArgumentException::class);
    $this->factory->assertSentCount(1);
});

it('propagates request replacements and attributes while only replacing the returned response', function () {
    $this->factory->fake(function (Request $request) {
        expect($request->attributes())->toBe(['trace' => [1, 2]])
            ->and($request->header('X-Replaced'))->toBe(['first', 'second']);

        return Factory::response('recorded', 503);
    });
    $client = $this->factory->withAttributes(['trace' => 1])->withAttributes(['trace' => 2]);
    $response = $client->beforeSending(function (Request $request, array $options, PendingRequest $pending) use ($client) {
        expect($pending)->toBe($client)->and($request->attributes())->toBe(['trace' => [1, 2]]);

        return new Request($request->toPsrRequest()->withHeader('X-Replaced', 'first'));
    })->beforeSending(fn ($request) => $request->toPsrRequest()->withAddedHeader('X-Replaced', 'second'))
        ->afterResponse(function (Response $response, Request $request) {
            expect($request->attributes())->toBe(['trace' => [1, 2]])->and($response->status())->toBe(503);

            return new Response(new PsrResponse(202));
        })->afterResponse(fn (Response $response) => expect($response->status())->toBe(202))
        ->retry(2)->get($this->url);

    expect($response->accepted())->toBeTrue();
    $this->factory->assertSentInOrder([
        fn ($request, $response) => $request->attributes() === ['trace' => [1, 2]] && $response->body() === 'recorded',
    ]);
});

it('keeps guarded requests inside a supplied client, even on redirects', function () {
    $handler = new MockHandler([new PsrResponse(500)]);
    $client = new Client(['handler' => HandlerStack::create($handler)]);
    $this->factory->fake(['api.test/users' => Factory::response('', 302, ['Location' => '/missing'])]);
    expect(fn () => $this->factory->setClient($client)->get($this->url))->toThrow(StrayRequestException::class)
        ->and(count($handler))->toBe(1);
    $this->factory->assertSentCount(1);
});

it('applies the pending throw predicate and passes the thrown exception to the callback', function () {
    $this->factory->fake(['*' => Factory::response('long message', 422)]);
    $skip = fn (Response $response) => $response->serverError();
    expect($this->factory->throwIf($skip)->get($this->url)->status())->toBe(422)
        ->and(fn () => $this->factory->throwUnless($skip)->get($this->url))->toThrow(RequestException::class);
    $observed = null;
    try {
        $this->factory->truncateExceptionsAt(4)->throw(function (Response $response, RequestException $e) use (&$observed) {
            expect($response)->toBe($e->response);
            $observed = $e;
        })->get($this->url);
        $this->fail('Expected a request exception.');
    } catch (RequestException $e) {
        expect($e)->toBe($observed)->and($e->getMessage())->toContain('long')->not->toContain('long message');
    }
});

it('rebuilds authorization and passes the attempted method and error to retry callbacks', function ($async) {
    $this->factory->fakeSequence()->pushStatus(401)->pushStatus(200);
    $events = [];
    $client = $this->factory->async($async)->withToken('old');
    $response = $client->retry(2, function ($attempt, RequestException $error) use (&$events) {
        $events[] = ['delay', $attempt, $error->getCode()];

        return 0;
    }, function ($error, PendingRequest $pending, $method) use (&$events, $client) {
        $events[] = ['when', $error->getCode(), $pending === $client, $method];
        $pending->withToken('new');

        return true;
    })->post($this->url, ['id' => 42]);
    $response = $async ? $response->wait() : $response;
    expect($response->ok())->toBeTrue()->and($events)->toBe([['when', 401, true, 'POST'], ['delay', 1, 401]]);
    $this->factory->assertSentInOrder([
        fn ($request) => $request->header('Authorization') === ['Bearer old'],
        fn ($request) => $request->header('Authorization') === ['Bearer new'],
    ]);
})->with([false, true]);

it('does not retry or re-enter a failing predicate', function ($async) {
    $this->factory->fakeSequence()->pushStatus(401)->pushStatus(200);
    $calls = 0;
    $client = $this->factory->async($async)->retry(3, 0, function () use (&$calls) {
        $calls++;
        throw new LogicException('stop');
    });
    if ($async) {
        expect($client->get($this->url)->wait())->toBeInstanceOf(LogicException::class);
    } else {
        expect(fn () => $client->get($this->url))->toThrow(LogicException::class, 'stop');
    }
    expect($calls)->toBe(1);
    $this->factory->assertSentCount(1);
})->with([false, true]);

it('preserves connection failures even when HTTP exceptions are disabled', function ($async) {
    $this->factory->fakeSequence()->pushFailedConnection('one')->pushFailedConnection('two');
    $client = $this->factory->async($async)->retry([0], 0, null, false);
    if ($async) {
        $result = $client->get($this->url)->wait();
        expect($result)->toBeInstanceOf(ConnectionException::class)->and($result->getMessage())->toBe('two');
        $this->factory->assertNothingSent();
    } else {
        expect(fn () => $client->get($this->url))->toThrow(ConnectionException::class, 'two');
        $this->factory->assertSentCount(2);
    }
    $this->factory->assertSequencesAreEmpty();
})->with([false, true]);

it('does not publish an interrupted transfer as a completed response', function ($async, $status) {
    $request = new PsrRequest('GET', $this->url);
    $partial = new PsrResponse($status, ['Content-Length' => '8'], 'bad');
    $error = class_exists(ResponseTimeoutException::class)
        ? new ResponseTimeoutException('timeout after headers', $request, $partial)
        : new GuzzleRequestException('partial file', $request, $partial, null, ['errno' => 18]);
    $mock = new MockHandler([$error, $error]);
    $sink = Utils::streamFor('original');
    $after = 0;
    $client = $this->factory->allowStrayRequests([$this->url])->setHandler($mock)->async($async)
        ->sink($sink)->retry(2, 0, null, false)->afterResponse(function () use (&$after) {
            $after++;
        });
    try {
        $result = $client->get($this->url);
        $this->assertTrue($async);
        $failure = $result->wait();
    } catch (ConnectionException $failure) {
        $this->assertFalse($async);
    }
    expect($failure)->toBeInstanceOf(ConnectionException::class)->and($failure->getPrevious())->toBe($error)
        ->and(count($mock))->toBe(0)->and($after)->toBe(0)->and((string) $sink)->toBe('original');
})->with([true, false])->with([200, 503]);

it('publishes a complete final error body even when the retry predicate throws', function ($async) {
    $this->factory->fakeSequence()->push('first', 503)->push('final', 422);
    $sink = Utils::streamFor('');
    $client = $this->factory->async($async)->sink($sink)->retry(2, 0, function ($error) {
        if ($error->response->status() === 422) {
            throw new LogicException('stop');
        }

        return true;
    });
    if ($async) {
        expect($client->get($this->url)->wait())->toBeInstanceOf(LogicException::class);
    } else {
        expect(fn () => $client->get($this->url))->toThrow(LogicException::class, 'stop');
    }
    expect((string) $sink)->toBe('final');
    $this->factory->assertSentCount(2);
})->with([true, false]);

it('leaves a download untouched when the final attempt has no response', function ($async) {
    $this->factory->fakeSequence()->push('first', 503)->pushFailedConnection('offline');
    $sink = Utils::streamFor('original');
    $client = $this->factory->async($async)->sink($sink)->retry(2, 0, null, false);
    if ($async) {
        expect($client->get($this->url)->wait())->toBeInstanceOf(ConnectionException::class);
    } else {
        expect(fn () => $client->get($this->url))->toThrow(ConnectionException::class, 'offline');
    }
    expect((string) $sink)->toBe('original');
})->with([true, false]);

it('replays streams from their original offset and only publishes the final body', function ($async, $seekable) {
    $stream = Utils::streamFor('skip:payload');
    $stream->seek(5);
    $stream = $seekable ? $stream : new NoSeekStream($stream);
    $sink = Utils::streamFor('');
    $bodies = [];
    $transport = function ($request) use (&$bodies) {
        $bodies[] = $request->getBody()->getContents();

        return Create::promiseFor(new PsrResponse(503, [], count($bodies) === 3 ? 'last' : 'long failure body'));
    };
    $response = $this->factory->allowStrayRequests([$this->url])->async($async)->setHandler($transport)
        ->withBody($stream, 'application/octet-stream')->sink($sink)->retry([0, 0], 0, null, false)->put($this->url);
    $response = $async ? $response->wait() : $response;
    expect($bodies)->toBe(['payload', 'payload', 'payload'])
        ->and($response->status())->toBe(503)->and($sink->getContents())->toBe('last');
})->with([[true, true], [true, false], [false, true], [false, false]]);

it('rewinds retry uploads to logical zero with only the remaining length', function ($async, $seekable, $payload) {
    $source = Utils::streamFor('skip:'.$payload);
    $source->seek(5);
    $stream = $seekable ? $source : new NoSeekStream($source);
    $attempts = [];
    $transport = function ($request) use (&$attempts) {
        $body = $request->getBody();
        $start = $body->tell();
        $body->rewind();
        $attempts[] = [$start, $body->getSize(), $request->getHeaderLine('Content-Length'), $body->getContents()];

        return Create::promiseFor(new PsrResponse(count($attempts) === 1 ? 503 : 200));
    };
    $response = $this->factory->allowStrayRequests([$this->url])->async($async)->setHandler($transport)
        ->withBody($stream, 'application/octet-stream')->retry(2)->put($this->url);
    $response = $async ? $response->wait() : $response;
    expect($response->ok())->toBeTrue()->and($attempts)->toHaveCount(2);
    foreach ($attempts as $attempt) {
        list($start, $size, $length, $bytes) = $attempt;
        expect($bytes)->toBe($payload)->and($start)->toBe(0)->and($size)->toBe(strlen($payload))
            ->and($length)->toBeIn($payload === '' ? ['', '0'] : ['7']);
    }
})->with([
    [false, true, 'payload'], [true, true, 'payload'], [false, false, 'payload'], [true, false, 'payload'],
    [false, true, ''], [true, false, ''],
]);

it('replays partially read uploads without pre-reading or guessing missing metadata', function ($async, $seekable, $method, $value, $prefix = 'skip:') {
    $offset = strlen($prefix);
    $source = Utils::streamFor($prefix.'payload');
    $source->seek($offset);
    $stream = FnStream::decorate($seekable ? $source : new NoSeekStream($source), [
        $method => static function () use (&$value, $offset) {
            if ($value === 'once') {
                $value = 'throws';

                return $offset;
            }
            if ($value === 'throws') {
                throw new RuntimeException('Unavailable stream metadata');
            }

            return $value;
        },
    ]);
    $attempts = [];
    $transport = function ($request) use (&$attempts, $source, $offset) {
        $first = ! $attempts;
        if ($first) {
            expect($source->tell())->toBe($offset);
        }
        $body = $request->getBody();
        $body->rewind();
        $attempts[] = [
            $body->getSize(), $request->getHeaderLine('Content-Length'),
            $first ? $body->read(3) : $body->getContents(), $source->tell() - $offset,
        ];

        return Create::promiseFor(new PsrResponse($first ? 503 : 200));
    };
    $response = $this->factory->allowStrayRequests([$this->url])->async($async)->setHandler($transport)
        ->withBody($stream)->retry(2)->put($this->url);
    $response = $async ? $response->wait() : $response;
    expect($response->ok())->toBeTrue()->and($attempts)->toBe([[null, '', 'pay', 3], [null, '', 'payload', 7]]);
})->with([
    [false, true, 'tell', 'throws'], [true, false, 'tell', 'throws'], [false, false, 'tell', -1],
    [true, true, 'tell', 'once'],
    [true, true, 'getSize', 'throws'], [false, false, 'getSize', 'throws'],
    [false, true, 'getSize', null], [true, false, 'getSize', null], [true, false, 'getSize', 0],
    [false, false, 'getSize', 0, ''],
]);

it('rewinds each multipart upload independently including empty and unknown length parts', function ($async, $unknown) {
    $file = Utils::streamFor('skip:payload');
    $file->seek(5);
    $pipe = Utils::streamFor('x:second');
    $pipe->seek(2);
    $pipe = new NoSeekStream($pipe);
    if ($unknown) {
        $pipe = FnStream::decorate($pipe, ['getSize' => fn () => null]);
    }
    $attempts = [];
    $transport = function ($request) use (&$attempts, $unknown) {
        $body = $request->getBody();
        $body->rewind();
        $wire = $body->getContents();
        $parts = [];
        foreach (array_slice(explode('--'.$body->getBoundary(), $wire), 1, -1) as $part) {
            list($headers, $contents) = explode("\r\n\r\n", $part, 2);
            preg_match('/\bname="([^"]+)"/', $headers, $match);
            $parts[$match[1]] = substr($contents, 0, -2);
        }
        $attempts[] = $parts;
        expect($request->getHeaderLine('Content-Length'))->toBe($unknown ? '' : (string) strlen($wire));

        return Create::promiseFor(new PsrResponse(count($attempts) === 1 ? 503 : 200));
    };
    $response = $this->factory->allowStrayRequests([$this->url])->async($async)->setHandler($transport)
        ->attach('pipe', $pipe, 'two.txt')->attach('empty', Utils::streamFor(''), 'empty.txt')
        ->retry(2)->post($this->url, [['name' => 'file', 'contents' => $file->detach(), 'filename' => 'one.txt']]);
    $response = $async ? $response->wait() : $response;
    $expected = ['file' => 'payload', 'pipe' => 'second', 'empty' => ''];
    expect($response->ok())->toBeTrue()->and($attempts)->toBe([$expected, $expected]);
})->with([[false, false], [true, true]]);

it('rejects a lazy stray request without reaching the network or treating it as an HTTP failure', function () {
    $mock = new MockHandler([new PsrResponse(500)]);
    $pending = $this->factory->setHandler($mock)->async()->retry(2, 0, null, false)->get($this->url);
    expect(fn () => $pending->wait())->toThrow(StrayRequestException::class)->and(count($mock))->toBe(1);
});
