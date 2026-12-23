<?php

namespace Jiannei\LaravelHttp\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use Jiannei\LaravelHttp\Client\ConnectionException;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\PendingRequest;
use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\RequestException;
use Jiannei\LaravelHttp\Client\Response;
use LogicException;
use PHPUnit\Framework\TestCase;

class PendingRequestTest extends TestCase
{
    public function testOptionsOverrideScalarsAndReplaceHeadersCaseInsensitively()
    {
        $options = (new PendingRequest)->timeout(2)->withToken('old')
            ->withHeaders(['X-List' => ['one', 'two'], 'X-Keep' => 'yes'])
            ->withOptions(['timeout' => 5, 'verify' => false, 'http_errors' => false])
            ->withDigestAuth('alice', 'pass')
            ->mergeOptions([
                'headers' => ['authorization' => 'Bearer new', 'X-List' => ['three']],
                'auth' => ['new', 'secret'],
                'verify' => true,
            ]);

        $this->assertSame(5, $options['timeout']);
        $this->assertTrue($options['verify']);
        $this->assertFalse($options['http_errors']);
        $this->assertSame(['new', 'secret'], $options['auth']);
        $this->assertCount(3, $options['headers']);
        $this->assertSame('Bearer new', $options['headers']['authorization']);
        $this->assertSame(['three'], $options['headers']['X-List']);
        $this->assertSame('yes', $options['headers']['X-Keep']);
    }

    public function testOnlyTheLastAuthenticationMethodIsSent()
    {
        $factory = new Factory;
        $factory->fake();
        $factory->withBasicAuth('old', 'secret')->withToken('new')->get('https://api.test/token');
        $factory->withDigestAuth('old', 'secret')->withToken('new')->get('https://api.test/token');
        $factory->withToken('old')->withBasicAuth('user', 'pass')->get('https://api.test/basic');

        $records = $factory->recorded()->all();
        $this->assertSame(['Bearer new'], $records[0][0]->header('Authorization'));
        $this->assertSame(['Bearer new'], $records[1][0]->header('Authorization'));
        $this->assertSame(['Basic '.base64_encode('user:pass')], $records[2][0]->header('Authorization'));

        $options = (new PendingRequest)->withToken('old')->withDigestAuth('user', 'pass')->mergeOptions();
        $this->assertArrayNotHasKey('Authorization', $options['headers'] ?? []);
        $this->assertSame(['user', 'pass', 'digest'], $options['auth']);
        $this->assertArrayNotHasKey('auth', (new PendingRequest)->withDigestAuth('old', 'secret')->withToken('new')->mergeOptions());
    }

    public function testHeaderNamesAreCaseInsensitiveWithinOneCall()
    {
        $factory = new Factory;
        $factory->fake();
        $factory->withHeaders([
            'Authorization' => 'old', 'authorization' => 'new',
            'x-list' => 'old', 'X-List' => ['one', 'two'],
        ])->get('https://api.test');

        $request = $factory->recorded()->first()[0];
        $this->assertSame(['new'], $request->header('Authorization'));
        $this->assertSame(['one', 'two'], $request->header('X-List'));
    }

    public function testNestedDataMergesMapsAndReplacesListsWithoutLeavingOldEntries()
    {
        $defaults = ['meta' => ['tenant' => 42, 'region' => 'us', 'ids' => [1, 2], 'tags' => ['old']]];
        $data = ['meta' => ['region' => 'eu', 'ids' => [3], 'tags' => []]];
        $expected = ['meta' => ['tenant' => 42, 'region' => 'eu', 'ids' => [3], 'tags' => []]];
        $factory = new Factory;
        $factory->fake();
        $factory->withOptions(['json' => $defaults])->post('https://api.test/json', $data);
        $factory->withOptions(['form_params' => $defaults])->asForm()->post('https://api.test/form', $data);
        $factory->withOptions(['query' => $defaults])->get('https://api.test/query', $data);
        $factory->withOptions(['json' => $defaults])->post('https://api.test/defaults');

        $records = $factory->recorded()->all();
        $this->assertSame($expected, json_decode($records[0][0]->body(), true));
        $this->assertSame(http_build_query($expected), $records[1][0]->body());
        $this->assertSame('https://api.test/query?'.http_build_query($expected), $records[2][0]->url());
        $this->assertSame($defaults, $records[3][0]->data());
    }

    public function testBeforeSendingRunsOncePerAttemptAndRetriesCountTheFirstRequest()
    {
        $factory = new Factory;
        $factory->fakeSequence()->pushStatus(429)->pushStatus(503)->push(['ok' => true]);
        $calls = [];
        $response = $factory->beforeSending(function (Request $request) use (&$calls) {
            $calls[] = $request->data();
        })->retry(3)->get('https://api.test/users?user%5Bid%5D=5#not-query');

        $this->assertSame(array_fill(0, 3, ['user' => ['id' => '5']]), $calls);
        $this->assertTrue($response['ok']);
        $factory->assertSentCount(3);
        $factory->assertSequencesAreEmpty();
    }

    public function testHttpExceptionsAreOptInUnlessRetrying()
    {
        $factory = new Factory;
        $factory->fakeSequence()->pushStatus(404)->pushStatus(500)->push('unavailable', 503);
        $missing = $factory->get('https://api.test/missing');
        $this->assertTrue($missing->clientError());
        $this->assertFalse($missing->serverError());
        $this->assertTrue($missing->failed());

        try {
            $factory->retry(2)->get('https://api.test/down');
            $this->fail('Expected the last response to be thrown.');
        } catch (RequestException $e) {
            $this->assertSame(503, $e->getCode());
            $this->assertSame('unavailable', $e->response->body());
        }

        $this->expectException(RequestException::class);
        $missing->throw();
    }

    public function testConnectionFailurePreservesPreviousExceptionAfterRetries()
    {
        $request = new PsrRequest('GET', 'https://api.test/');
        $error = new ConnectException('unreachable', $request);
        $handler = new MockHandler([$error, $error]);

        try {
            (new PendingRequest)->withOptions(['handler' => $handler])->retry(2)->get('https://api.test/');
            $this->fail('Expected a connection error.');
        } catch (ConnectionException $e) {
            $this->assertSame($error, $e->getPrevious());
            $this->assertCount(0, $handler);
        }
    }

    public function testTimeoutBeforeResponseHeadersIsAConnectionFailure()
    {
        if (! class_exists(NetworkTimeoutException::class)) {
            $this->markTestSkipped('Guzzle 8 distinguishes network and connection timeouts.');
        }

        $request = new PsrRequest('GET', 'https://api.test/');
        $error = new NetworkTimeoutException('timeout', $request);

        try {
            (new PendingRequest)->send('GET', 'https://api.test/', ['handler' => new MockHandler([$error])]);
            $this->fail('Expected a connection error.');
        } catch (ConnectionException $e) {
            $this->assertSame($error, $e->getPrevious());
        }
    }

    public function testFirstMatchingFakeDoesNotConsumeFallbackSequence()
    {
        $factory = new Factory;
        $fallback = $factory->sequence()->pushStatus(418);
        $factory->fake(['api.test/users' => [], '*' => $fallback]);

        $this->assertSame([], $factory->get('https://api.test/users')->json());
        $this->assertFalse($fallback->isEmpty());
        $this->assertSame(418, $factory->get('https://api.test/other')->status());
        $factory->assertSequencesAreEmpty();
    }

    public function testUnmatchedFakeReachesTheConfiguredTransportAndIsRecorded()
    {
        $factory = new Factory;
        $factory->fake(['other.test/*' => Factory::response('stub')]);
        $handler = new MockHandler([new PsrResponse(202, ['X-Trace' => 'a'], 'transport')]);
        $stats = null;
        $response = $factory->baseUrl('https://api.test/v1/')->withOptions([
            'handler' => $handler,
            'on_stats' => function ($value) use (&$stats) {
                $stats = $value;
            },
        ])->withMiddleware(function ($next) {
            return function ($request, $options) use ($next) {
                return $next($request->withHeader('X-Transport', 'yes'), $options);
            };
        })->patch('/users', ['active' => false]);

        $this->assertSame('transport', $response->body());
        $this->assertSame('a', $response->header('x-trace'));
        $this->assertSame($stats, $response->transferStats);
        $this->assertSame('https://api.test/v1/users', (string) $response->effectiveUri());
        $this->assertSame('yes', $handler->getLastRequest()->getHeaderLine('X-Transport'));
        $this->assertSame('{"active":false}', (string) $handler->getLastRequest()->getBody());
        $factory->assertSent(function (Request $request, Response $response) {
            return $request->method() === 'PATCH' && $response->status() === 202;
        });
    }

    public function testRedirectsOnAnExistingStackStillPassThroughFakesAndRecording()
    {
        $handler = new MockHandler([
            new PsrResponse(302, ['Location' => '/next?page=2']),
            new PsrResponse(200, [], 'transport'),
        ]);
        $stack = HandlerStack::create($handler);
        $factory = new Factory;
        $factory->fake(['api.test/next*' => Factory::response('fake')]);
        $seen = [];
        $response = $factory->withOptions(['handler' => $stack])
            ->beforeSending(function (Request $request) use (&$seen) {
                $seen[] = $request->data();
            })->get('https://api.test/start', ['page' => 1]);

        $this->assertSame('fake', $response->body());
        $this->assertSame([['page' => 1], ['page' => '2']], $seen);
        $this->assertSame(['page' => '2'], $factory->recorded()->last()[0]->data());
        $factory->assertSentCount(2);
        $this->assertCount(1, $handler);

        $other = (new PendingRequest)->withOptions(['handler' => $stack])->get('https://api.test/next');
        $this->assertSame('transport', $other->body());
        $factory->assertSentCount(2);
    }

    public function testRedirectDataFollowsTheNewMethodWithoutLosingPreservedBodies()
    {
        $factory = new Factory;
        $factory->fakeSequence('api.test/s*')->push('', 307, ['Location' => '/same'])
            ->push('', 302, ['Location' => '/list?sort=asc']);
        $factory->stubUrl('api.test/list*', function (Request $request, array $options) {
            return Factory::response([$request->data(), $options['laravel_data']]);
        });
        $response = $factory->post('https://api.test/start', ['item' => 42]);
        $records = $factory->recorded()->all();
        $this->assertSame('POST', $records[1][0]->method());
        $this->assertSame(['item' => 42], $records[1][0]->data());
        $this->assertSame('GET', $records[2][0]->method());
        $this->assertSame(['sort' => 'asc'], $records[2][0]->data());
        $this->assertSame([['sort' => 'asc'], ['sort' => 'asc']], $response->json());
    }

    public function testRedirectWithAPreservedGetBodyDoesNotReplaceItWithQueryData()
    {
        $factory = new Factory;
        $factory->fakeSequence()->push('', 307, ['Location' => '/next?other=1'])->pushStatus(200);
        $factory->send('GET', 'https://api.test/start', ['json' => ['id' => 42]]);

        $request = $factory->recorded()->last()[0];
        $this->assertSame('{"id":42}', $request->body());
        $this->assertSame(['id' => 42], $request->data());
    }

    public function testRetriedDownloadsWriteOnlyTheFinalResponseToTheSink()
    {
        foreach ([fopen('php://temp', 'w+'), Utils::streamFor('')] as $sink) {
            $factory = new Factory;
            $factory->fakeSequence()->push('long failure message', 503)->push('ok');
            $response = $factory->sink($sink)->retry(2)->get('https://api.test/download');

            $this->assertSame('ok', $response->body());
            $this->assertSame('ok', is_resource($sink) ? stream_get_contents($sink) : $sink->getContents());
            $factory->assertSentCount(2);
        }
    }

    public function testExhaustedRetriesStillWriteTheLastErrorBody()
    {
        $factory = new Factory;
        $factory->fakeSequence()->push('first failure', 503)->push('last', 500);
        $sink = fopen('php://temp', 'w+');
        try {
            $factory->retry(2)->sink($sink)->get('https://api.test/download');
            $this->fail('Expected the last response to be thrown.');
        } catch (RequestException $e) {
            $this->assertSame('last', $e->response->body());
            $this->assertSame('last', stream_get_contents($sink));
        }
    }

    public function testStreamIsNotReadForAssertionsAndIsClearedAfterSending()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\x00hello");
        rewind($stream);
        $factory = new Factory;
        $factory->fake();
        $client = $factory->withBody($stream, 'application/octet-stream');
        $client->put('https://api.test/one');
        $client->put('https://api.test/two');

        $records = $factory->recorded()->all();
        $this->assertSame([], $records[0][0]->data());
        $this->assertSame(0, ftell($stream));
        $this->assertSame("\x00hello", $records[0][0]->body());
        $this->assertSame('', $records[1][0]->body());
    }

    public function testSeekableBodiesCanBeReplayedAfterTheTransportConsumesThem()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'bytes');
        rewind($stream);
        $sent = [];
        $transport = function ($request) use (&$sent) {
            $sent[] = $request->getBody()->getContents();

            return Create::promiseFor(new PsrResponse(count($sent) === 1 ? 503 : 200));
        };

        (new PendingRequest)->withOptions(['handler' => $transport])->retry(2)
            ->withBody($stream, 'application/octet-stream')->post('https://api.test/upload');

        $this->assertSame(['bytes', 'bytes'], $sent);
    }

    public function testMultipartStreamsAreReplayedOnRetry()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'document contents');
        rewind($stream);
        $sent = [];
        $transport = function ($request) use (&$sent) {
            $sent[] = $request->getBody()->getContents();

            return Create::promiseFor(new PsrResponse(count($sent) === 1 ? 503 : 200));
        };

        (new PendingRequest)->withOptions(['handler' => $transport])->retry(2)
            ->attach('doc', $stream, 'data.txt')->post('https://api.test/upload');

        $this->assertCount(2, $sent);
        foreach ($sent as $body) {
            $this->assertNotFalse(strpos($body, 'document contents'));
        }
    }

    public function testMultipartPreservesEmptyFilesAndDoesNotReuseAttachments()
    {
        $factory = new Factory;
        $factory->fake();
        $client = $factory->asJson()->attach('doc', '', 'empty.txt')->attach('digit', '0', 'zero.txt');
        $client->post('https://api.test/upload');
        $client->post('https://api.test/next', ['field' => 'text']);

        $records = $factory->recorded()->all();
        $this->assertTrue($records[0][0]->hasFile('doc', '', 'empty.txt'));
        $this->assertTrue($records[0][0]->hasFile('digit', '0', 'zero.txt'));
        $this->assertFalse($records[1][0]->hasFile('doc'));
    }

    public function testFactoryPendingRequestAndResponseMacrosDoNotShareState()
    {
        Factory::mixin(new class
        {
            protected function testApi()
            {
                return function () {
                    return $this->baseUrl('https://api.test')->withToken('macro');
                };
            }
        });
        PendingRequest::macro('testHeaders', function () {
            return $this->acceptJson();
        });
        Response::macro('testStatus', function () {
            return $this->status();
        });

        $factory = new Factory;
        $factory->fake();
        $response = $factory->testApi()->testHeaders()->get('/one');
        $factory->get('https://api.test/two');
        $this->assertSame(200, $response->testStatus());
        $this->assertFalse(Response::hasMacro('testApi'));
        $factory->assertSent(function (Request $request) {
            return $request->url() === 'https://api.test/one'
                && $request->hasHeader('authorization', 'Bearer macro')
                && $request->hasHeader('Accept', 'application/json');
        });
        $factory->assertSent(function (Request $request) {
            return $request->url() === 'https://api.test/two' && ! $request->hasHeader('Authorization');
        });
    }

    public function testStaticMacroAndMixinWithoutReplacement()
    {
        Factory::macro('testStatic', static function () {
            return 'first';
        });
        Factory::mixin(new class
        {
            public function testStatic()
            {
                return function () {
                    return 'second';
                };
            }
        }, false);

        $this->assertSame('first', (new Factory)->testStatic());
        $this->assertSame('first', Factory::testStatic());
    }

    public function testRawJsonAndFormBodiesAreAvailableToRequestAssertions()
    {
        $factory = new Factory;
        $factory->fake();
        $factory->withBody('{"name":"Ada"}', 'application/json')->post('https://api.test/json');
        $factory->withBody('page=2', 'application/x-www-form-urlencoded')->put('https://api.test/form');
        $factory->head('https://api.test/head?sort=asc');
        $records = $factory->recorded()->all();
        $this->assertSame(['name' => 'Ada'], $records[0][0]->data());
        $this->assertSame(['page' => '2'], $records[1][0]->data());
        $this->assertSame(['sort' => 'asc'], $records[2][0]->data());
        $this->expectException(LogicException::class);
        unset($records[2][0]['sort']);
    }

    public function testResponseArrayAccessIsReadOnly()
    {
        $factory = new Factory;
        $factory->fake(['*' => ['id' => 42]]);
        $response = $factory->get('https://api.test');
        $this->assertSame(42, $response['id']);
        $this->expectException(LogicException::class);
        $response['id'] = 7;
    }
}
