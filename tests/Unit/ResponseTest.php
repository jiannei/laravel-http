<?php

namespace Jiannei\LaravelHttp\Tests\Unit;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Jiannei\LaravelHttp\Client\RequestException;
use Jiannei\LaravelHttp\Client\Response;
use JsonException;
use LogicException;
use Symfony\Component\Process\Process;

afterEach(function () {
    Response::flushState();
    RequestException::truncate();
});

it('only evaluates a JSON default for a missing path', function () {
    $response = new Response(new PsrResponse(200, [], '{"user":{"id":42,"name":null,"active":false,"a.b":0}}'));
    $calls = 0;
    $default = function () use (&$calls) {
        $calls++;

        return 'missing';
    };

    expect($response->json('user.id'))->toBe(42)
        ->and($response->json('user.name', $default))->toBeNull()
        ->and($response->json('user.active', $default))->toBeFalse()
        ->and($response->json(['user', 'a.b'], $default))->toBe(0)
        ->and($response->json('user.name.first', $default))->toBe('missing')
        ->and($response->json('user.missing', 'n/a'))->toBe('n/a')
        ->and($calls)->toBe(1);
});

it('preserves null wildcard results and collapses nested wildcards', function () {
    $response = new Response(new PsrResponse(200, [], json_encode([
        'teams' => [
            'a' => ['users' => [['id' => 1], ['id' => null], []]],
            'b' => [],
            'c' => ['users' => [['id' => 2]]],
        ],
        'empty' => [],
        'literal' => ['*' => 1, '{first}' => 2, '{last}' => 3],
    ])));

    expect($response->json('teams.*.users.*.id', 'n/a'))->toBe([1, null, null, 2])
        ->and($response->json('teams.a.users.*.id', 'n/a'))->toBe([1, null, null])
        ->and($response->json('teams.{first}.users.0.id'))->toBe(1)
        ->and($response->json('teams.{last}.users.{last}.id'))->toBe(2)
        ->and($response->json('teams.a.users.0.id.*', 'n/a'))->toBe('n/a')
        ->and($response->json('empty.*.id', 'n/a'))->toBe([])
        ->and($response->json('empty.{first}', 'n/a'))->toBe('n/a')
        ->and($response->json('literal.\\*'))->toBe(1)
        ->and($response->json('literal.\\{first}'))->toBe(2)
        ->and($response->json('literal.\\{last}'))->toBe(3);
});

it('caches even scalar and null decoding results until the flags change', function (string $body, $expected) {
    $response = new class(new PsrResponse(200, [], $body)) extends Response {
        public $reads = 0;

        public function body()
        {
            $this->reads++;

            return parent::body();
        }
    };

    expect($response->json(null, 'default'))->toBe($expected)
        ->and($response->json('key', 'default'))->toBe('default')
        ->and($response->reads)->toBe(1)
        ->and($response->json(null, null, JSON_BIGINT_AS_STRING))->toBe($expected)
        ->and($response->reads)->toBe(2)
        ->and($response->json())->toBe($expected)
        ->and($response->reads)->toBe(3);
})->with([
    ['null', null], ['not JSON', null], ['false', false], ['0', 0], ['"body"', 'body'],
]);

it('uses the effective flags for each JSON view and resets the default independently', function () {
    $id = '18446744073709551616';
    $response = new Response(new PsrResponse(200, [], '{"user":{"id":'.$id.'}}'));

    expect($response->json('user.id'))->toBeFloat()
        ->and($response->collect('user', JSON_BIGINT_AS_STRING))->toBeInstanceOf(Collection::class)
        ->and($response->collect('user', JSON_BIGINT_AS_STRING)->all())->toBe(['id' => $id])
        ->and($response->fluent('user', JSON_BIGINT_AS_STRING))->toBeInstanceOf(Fluent::class)
        ->and($response->fluent('user', JSON_BIGINT_AS_STRING)->id)->toBe($id)
        ->and($response->object(JSON_BIGINT_AS_STRING)->user->id)->toBe($id);

    RequestException::truncateAt(5);
    Response::$defaultJsonDecodingFlags = JSON_BIGINT_AS_STRING;
    expect($response->json('user.id'))->toBe($id)
        ->and($response['user']['id'])->toBe($id)
        ->and($response->object()->user->id)->toBe($id)
        ->and($response->collect('user.id')->all())->toBe([$id])
        ->and($response->fluent('user')->id)->toBe($id)
        ->and($response->json('user.id', null, 0))->toBeFloat()
        ->and($response->object(0)->user->id)->toBeFloat()
        ->and($response->collect('missing')->all())->toBe([])
        ->and($response->fluent('missing')->toArray())->toBe([]);

    Response::flushState();
    expect(Response::$defaultJsonDecodingFlags)->toBe(0)
        ->and($response->json('user.id'))->toBeFloat()
        ->and(RequestException::$truncateAt)->toBe(5);
});

it('propagates decoding failures without caching the failed flags', function () {
    $response = new Response(new PsrResponse(200, [], '{broken'));
    expect($response->json())->toBeNull();

    Response::$defaultJsonDecodingFlags = JSON_THROW_ON_ERROR;
    expect(fn () => $response->json())->toThrow(JsonException::class)
        ->and(fn () => $response->collect())->toThrow(JsonException::class)
        ->and(fn () => $response->fluent())->toThrow(JsonException::class)
        ->and(fn () => $response->object())->toThrow(JsonException::class)
        ->and($response->json('missing', 42, 0))->toBe(42);
});

it('wraps the current stream without reading or rewinding it and can close it', function () {
    $body = new NoSeekStream(Utils::streamFor('abcdef'));
    $response = new Response(new PsrResponse(200, [], $body));
    $body->read(2);
    $resource = $response->resource();

    try {
        expect(is_resource($resource))->toBeTrue()
            ->and($body->tell())->toBe(2)
            ->and(stream_get_contents($resource))->toBe('cdef');
    } finally {
        fclose($resource);
    }

    expect($response->close())->toBe($response)
        ->and($body->isReadable())->toBeFalse();
});

it('returns the PSR reason phrase and optional transfer information', function () {
    $psr = new PsrResponse(202, [], '', '1.1', 'In the queue');
    $response = new Response($psr);
    expect($response->reason())->toBe('In the queue')
        ->and($response->effectiveUri())->toBeNull()
        ->and($response->handlerStats())->toBe([]);

    $request = new PsrRequest('GET', 'https://api.test/items');
    $response->transferStats = new TransferStats($request, $psr, 0.5, null, ['total_time' => 0.5]);
    expect($response->effectiveUri())->toBe($request->getUri())
        ->and($response->handlerStats())->toBe(['total_time' => 0.5]);
});

it('recognizes the exact status code', function (int $status, string $method) {
    expect((new Response(new PsrResponse($status)))->{$method}())->toBeTrue()
        ->and((new Response(new PsrResponse($status + 1)))->{$method}())->toBeFalse();
})->with([
    [200, 'ok'], [201, 'created'], [202, 'accepted'], [204, 'noContent'],
    [301, 'movedPermanently'], [302, 'found'], [304, 'notModified'],
    [400, 'badRequest'], [401, 'unauthorized'], [402, 'paymentRequired'],
    [403, 'forbidden'], [404, 'notFound'], [408, 'requestTimeout'], [409, 'conflict'],
    [422, 'unprocessableContent'], [422, 'unprocessableEntity'], [429, 'tooManyRequests'],
]);

it('requires a strictly empty body and the requested status for no content', function () {
    expect((new Response(new PsrResponse(204, [], '0')))->noContent())->toBeFalse()
        ->and((new Response(new PsrResponse(202)))->noContent(202))->toBeTrue()
        ->and((new Response(new PsrResponse(202)))->noContent())->toBeFalse();
});

it('taps any response but only calls onError and converts exceptions for failures', function (int $status, string $category) {
    $response = new Response(new PsrResponse($status));
    $calls = [];
    $record = function (Response $value) use (&$calls) {
        $calls[] = $value;
    };
    $failed = $status >= 400;

    expect($response->{$category}())->toBeTrue()
        ->and($response->failed())->toBe($failed)
        ->and($response->tap($record)->onError($record))->toBe($response)
        ->and($response->tap()->status())->toBe($response)
        ->and($calls)->toBe($failed ? [$response, $response] : [$response]);

    if ($failed) {
        $exception = $response->toException();
        expect($exception)->toBeInstanceOf(RequestException::class)
            ->and($exception->getCode())->toBe($status)
            ->and($exception->response)->toBe($response);
    } else {
        expect($response->toException())->toBeNull()
            ->and($response->throw($record)->throwIf(true)->throwUnless(false))->toBe($response)
            ->and($calls)->toBe([$response]);
    }
})->with([
    [200, 'successful'], [299, 'successful'], [300, 'redirect'], [304, 'redirect'],
    [399, 'redirect'], [400, 'clientError'], [499, 'clientError'], [500, 'serverError'], [599, 'serverError'],
]);

it('passes the response and the exact exception to the callback before throwing', function () {
    $response = new Response(new PsrResponse(422, [], 'invalid'));
    $seen = [];
    $callback = function (Response $value, RequestException $exception) use (&$seen) {
        $seen[] = [$value, $exception];
    };

    expect(fn () => $response->throw($callback))->toThrow(function (RequestException $exception) use (&$seen, $response) {
        expect($seen)->toBe([[$response, $exception]])
            ->and($exception->getMessage())->toBe("HTTP request returned status code 422:\ninvalid\n");
    });

    expect(fn () => $response->throw(function () {
        throw new LogicException('callback failed');
    }))->toThrow(LogicException::class, 'callback failed');
});

it('evaluates conditional throws against the response and selects the correct error family', function () {
    $client = new Response(new PsrResponse(404));
    $server = new Response(new PsrResponse(503));
    $isClient = fn (Response $value) => $value === $client;
    $called = false;
    $callback = function () use (&$called) {
        $called = true;
    };

    expect($client->throwIf(false)->throwUnless($isClient)->throwIfServerError())->toBe($client)
        ->and($server->throwIf($isClient)->throwUnless(true)->throwIfClientError())->toBe($server)
        ->and(fn () => $client->throwIf($isClient, $callback))->toThrow(RequestException::class)
        ->and($called)->toBeTrue()
        ->and(fn () => $server->throwUnless($isClient))->toThrow(RequestException::class)
        ->and(fn () => $client->throwIfClientError())->toThrow(RequestException::class)
        ->and(fn () => $server->throwIfServerError())->toThrow(RequestException::class);
});

it('can throw for successful statuses using integers or predicates and the local truncation setting', function () {
    $response = (new Response(new PsrResponse(201, [], 'created')))->truncateExceptionsAt(3);
    $matches = fn (int $status, Response $value) => $status === 201 && $value === $response;

    expect($response->throwIfStatus(200)->throwUnlessStatus(201)->throwUnlessStatus($matches))->toBe($response)
        ->and(fn () => $response->throwIfStatus(201))->toThrow(RequestException::class)
        ->and(fn () => $response->throwUnlessStatus(200))->toThrow(RequestException::class)
        ->and(fn () => $response->throwUnlessStatus(fn () => false))->toThrow(RequestException::class)
        ->and(fn () => $response->throwIfStatus($matches))->toThrow(function (RequestException $exception) use ($response) {
            expect($exception->response)->toBe($response)
                ->and($exception->getCode())->toBe(201)
                ->and($exception->getMessage())->toBe("HTTP request returned status code 201:\ncre (truncated...)\n");
        });
});

it('summarizes printable bodies at 120 bytes by default and refreshes only once on report', function () {
    $body = str_repeat('a', 120);
    $prefix = "HTTP request returned status code 500:\n";
    $response = new Response(new PsrResponse(500, [], $body.'b'));
    $exception = $response->toException();

    expect($exception->truncateExceptionsAt)->toBeNull()
        ->and($exception->hasBeenSummarized)->toBeFalse()
        ->and($exception->getMessage())->toBe($prefix.$body." (truncated...)\n");

    RequestException::truncateAt(3);
    expect($exception->report())->toBeFalse()
        ->and($exception->hasBeenSummarized)->toBeTrue()
        ->and($exception->getMessage())->toBe($prefix."aaa (truncated...)\n");

    RequestException::truncate();
    expect($exception->report())->toBeFalse()
        ->and($exception->getMessage())->toBe($prefix."aaa (truncated...)\n")
        ->and($response->toException()->getMessage())->toBe($prefix.$body." (truncated...)\n");
});

it('keeps only complete UTF-8 characters at the default byte limit', function (int $padding, string $tail, string $kept) {
    $prefix = str_repeat('a', $padding);
    $response = new Response(new PsrResponse(500, [], $prefix.$tail));
    $message = $response->toException()->getMessage();

    expect(json_encode($message))->toBeString()
        ->and($message)->toBe("HTTP request returned status code 500:\n{$prefix}{$kept} (truncated...)\n");
})->with([
    [119, '中文', ''], [118, '中文', ''], [117, '中文', '中'], [119, 'é', ''], [119, '😀', ''],
]);

it('omits invalid UTF-8 rather than treating it as a split character', function (string $contents, int $limit) {
    $body = Utils::streamFor($contents);
    $body->seek(1);
    $response = (new Response(new PsrResponse(400, [], $body)))->truncateExceptionsAt($limit);
    $message = $response->toException()->getMessage();

    expect(json_encode($message))->toBeString()
        ->and($message)->toBe('HTTP request returned status code 400')
        ->and($body->tell())->toBe(1);
})->with([
    'invalid byte' => ["a\xFFb", 120],
    'incomplete at EOF' => ["a\xE4\xB8", 120],
    'invalid continuation beyond the limit' => ["a\xE4x", 2],
    'invalid byte before a split character' => ["a\xFF中文", 3],
]);

it('bounds short reads and detects truncation without a known body size', function (string $contents, $expected, int $budget) {
    $stream = Utils::streamFor($contents);
    $read = 0;
    $unbounded = function () {
        throw new LogicException('Unbounded body read');
    };
    $body = FnStream::decorate($stream, [
        'getSize' => function () {
            return null;
        },
        'getContents' => $unbounded,
        '__toString' => $unbounded,
        'read' => function ($length) use ($stream, &$read, $budget) {
            expect($read + $length)->toBeLessThanOrEqual($budget);
            $chunk = $stream->read(min(2, $length));
            $read += strlen($chunk);

            return $chunk;
        },
    ]);
    $response = (new Response(new PsrResponse(503, [], $body)))->truncateExceptionsAt(4);
    $message = 'HTTP request returned status code 503';

    expect($response->toException()->getMessage())->toBe($expected === null ? $message : $message.":\n{$expected}\n")
        ->and($body->tell())->toBe(0);
})->with([
    'empty' => ['', null, 4],
    'short' => ['0', '0', 4],
    'exact' => ['a中', 'a中', 4 + 1],
    'long' => [str_repeat('abcd', 100), 'abcd (truncated...)', 4 + 1],
    'split character' => ['abc😀more', 'abc (truncated...)', 4 + 3],
]);

it('uses a single short read for known-length exception summaries', function () {
    $stream = Utils::streamFor('abcdef');
    $stream->seek(1);
    $body = FnStream::decorate($stream, [
        'read' => function ($length) use ($stream) {
            if ($stream->tell() >= 2) {
                throw new LogicException('Unexpected second read');
            }

            return $stream->read(min(2, $length));
        },
    ]);
    $response = (new Response(new PsrResponse(503, [], $body)))->truncateExceptionsAt(4);
    $seen = null;
    try {
        $response->throw(function ($response, $error) use (&$seen) {
            $seen = $error;
        });
        $this->fail('Expected an HTTP exception.');
    } catch (RequestException $error) {
        expect($error)->toBe($seen)->and($error->getCode())->toBe(503)
            ->and($error->getMessage())->toContain('ab (truncated...)')->and($stream->tell())->toBe(1);
    }
});

it('restores the initial cursor even when a summary read fails', function () {
    $stream = Utils::streamFor('error');
    $body = FnStream::decorate($stream, [
        'read' => function () use ($stream) {
            $stream->read(1);

            throw new LogicException('Read failed');
        },
    ]);
    $response = new Response(new PsrResponse(500, [], $body));

    expect(function () use ($response) {
        $response->toException();
    })->toThrow(LogicException::class, 'Read failed')
        ->and($body->tell())->toBe(0);
});

it('gives per-response overrides precedence without changing other exception messages', function () {
    $psr = new PsrResponse(422, ['X-Example' => 'yes'], 'payload', '1.1', 'Invalid');
    $response = new Response($psr);
    $other = new Response($psr);
    $prefix = "HTTP request returned status code 422:\n";
    $full = $prefix."HTTP/1.1 422 Invalid\r\nX-Example: yes\r\n\r\npayload\n";

    RequestException::truncateAt(2);
    expect($response->dontTruncateExceptions())->toBe($response)
        ->and($response->toException()->getMessage())->toBe($full)
        ->and($other->toException()->getMessage())->toBe($prefix."pa (truncated...)\n");

    RequestException::dontTruncate();
    expect($response->truncateExceptionsAt(4))->toBe($response)
        ->and($response->toException()->getMessage())->toBe($prefix."payl (truncated...)\n")
        ->and($other->toException()->getMessage())->toBe($full);
});

it('summarizes from the beginning after a partial read without losing the stream position', function () {
    $body = Utils::streamFor('unavailable');
    $response = (new Response(new PsrResponse(503, [], $body)))->truncateExceptionsAt(4);
    $body->read(2);

    expect(fn () => $response->throw())->toThrow(function (RequestException $exception) {
        expect($exception->getMessage())->toBe("HTTP request returned status code 503:\nunav (truncated...)\n");
    });
    expect($body->getContents())->toBe('available');
});

it('omits empty or binary summaries and never consumes non-seekable error bodies', function () {
    $message = 'HTTP request returned status code 400';
    $body = new NoSeekStream(Utils::streamFor('unread'));
    $response = new Response(new PsrResponse(400, [], $body));

    expect((new Response(new PsrResponse(400)))->toException()->getMessage())->toBe($message)
        ->and((new Response(new PsrResponse(400, [], "a\0b")))->toException()->getMessage())->toBe($message)
        ->and($response->toException()->getMessage())->toBe($message)
        ->and($response->dontTruncateExceptions()->toException()->getMessage())->toBe($message)
        ->and($body->tell())->toBe(0);
});

it('dumps the request, selected JSON and headers before exiting', function (string $method) {
    $process = new Process([PHP_BINARY, '-r', <<<'PHP'
        use GuzzleHttp\Psr7\Request;
        use GuzzleHttp\Psr7\Response as PsrResponse;
        use GuzzleHttp\TransferStats;
        use Jiannei\LaravelHttp\Client\Response;

        function dump($value) {
            echo json_encode($value, JSON_UNESCAPED_SLASHES), "\n";
        }

        require 'vendor/autoload.php';
        (new Response(new PsrResponse(200, [], 'plain text')))->dump();
        $response = new Response(new PsrResponse(202, ['X-Id' => 'abc'], '{"items":[{"id":5}]}'));
        $response->transferStats = new TransferStats(new Request('GET', 'https://api.test/items'));

        if ($argv[1] === 'dd') {
            $response->dumpHeaders()->dd('items.*.id');
        } else {
            $response->dump('items.*.id')->ddHeaders();
        }
        PHP, $method], dirname(__DIR__, 2));

    $headers = '{"X-Id":["abc"]}'."\n";
    $body = json_encode('"GET https://api.test/items" 202', JSON_UNESCAPED_SLASHES)."\n[5]\n";
    expect($process->run())->toBe(1)
        ->and($process->getErrorOutput())->toBe('')
        ->and($process->getOutput())->toBe("\"plain text\"\n".($method === 'dd' ? $headers.$body : $body.$headers));
})->with(['dd', 'ddHeaders']);
