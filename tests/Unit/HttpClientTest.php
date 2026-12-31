<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from laravel/framework v7.30.7, including the test.txt fixture:
 * https://github.com/laravel/framework/blob/v7.30.7/tests/Http/HttpClientTest.php
 * https://github.com/laravel/framework/blob/v7.30.7/tests/Http/fixtures/test.txt
 *
 * The MIT License (MIT)
 *
 * Copyright (c) Taylor Otwell
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */

namespace Jiannei\LaravelHttp\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Jiannei\LaravelHttp\Client\Request;
use OutOfBoundsException;

beforeEach(function () {
    $this->transport = new MockHandler([new PsrResponse(500)]);
    $this->factory->globalOptions(['handler' => $this->transport]);
});

afterEach(function () {
    expect(1 - count($this->transport))->toBe(0);
});

it('returns an OK response for unstubbed URLs after faking', function () {
    $this->factory->fake();

    $response = $this->factory->post('http://laravel.com/test-missing-page');

    expect($response->ok())->toBeTrue();
});

it('exposes the response body as a string, array and object', function () {
    $this->factory->fake([
        '*' => ['result' => ['foo' => 'bar']],
    ]);

    $response = $this->factory->get('http://foo.com/api');

    expect($response->body())->toBe('{"result":{"foo":"bar"}}')
        ->and((string) $response)->toBe('{"result":{"foo":"bar"}}')
        ->and($response->json())->toBeArray()
        ->and($response->json()['result'])->toBe(['foo' => 'bar'])
        ->and($response['result'])->toBe(['foo' => 'bar'])
        ->and($response->object())->toBeObject()
        ->and($response->object()->result->foo)->toBe('bar');
});

it('matches URL stubs by path and falls back to the wildcard', function () {
    $this->factory->fake([
        'foo.com/*' => ['page' => 'foo'],
        'bar.com/*' => ['page' => 'bar'],
        '*' => ['page' => 'fallback'],
    ]);

    $fooResponse = $this->factory->post('http://foo.com/test');
    $barResponse = $this->factory->post('http://bar.com/test');
    $fallbackResponse = $this->factory->post('http://fallback.com/test');

    expect($fooResponse['page'])->toBe('foo')
        ->and($barResponse['page'])->toBe('bar')
        ->and($fallbackResponse['page'])->toBe('fallback');

    $this->factory->assertSent(fn (Request $request) => $request->url() === 'http://foo.com/test'
        && $request->hasHeader('Content-Type', 'application/json'));
});

it('sends JSON data with single and multi-value headers', function () {
    $this->factory->fake();

    $this->factory->withHeaders([
        'X-Test-Header' => 'foo',
        'X-Test-ArrayHeader' => ['bar', 'baz'],
    ])->post('http://foo.com/json', [
        'name' => 'Taylor',
    ]);

    $this->factory->assertSent(fn (Request $request) => $request->url() === 'http://foo.com/json'
        && $request->hasHeader('Content-Type', 'application/json')
        && $request->hasHeader('X-Test-Header', 'foo')
        && $request->hasHeader('X-Test-ArrayHeader', ['bar', 'baz'])
        && $request['name'] === 'Taylor');
});

it('sends form-encoded data', function () {
    $this->factory->fake();

    $this->factory->asForm()->post('http://foo.com/form', [
        'name' => 'Taylor',
        'title' => 'Laravel Developer',
    ]);

    $this->factory->assertSent(fn (Request $request) => $request->url() === 'http://foo.com/form'
        && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
        && $request['name'] === 'Taylor');
});

it('confirms that a request with a different payload was not sent', function () {
    $this->factory->fake();

    $this->factory->post('http://foo.com/form', ['name' => 'Taylor']);

    $this->factory->assertNotSent(fn (Request $request) => $request->url() === 'http://foo.com/form'
        && $request['name'] === 'Peter');
});

it('confirms that nothing was sent after faking', function () {
    $this->factory->fake();

    $this->factory->assertNothingSent();
});

it('counts each request sent', function () {
    $this->factory->fake();
    $this->factory->assertSentCount(0);

    $this->factory->post('http://foo.com/form', ['name' => 'Taylor']);
    $this->factory->assertSentCount(1);

    $this->factory->post('http://foo.com/form', ['name' => 'Jim']);
    $this->factory->assertSentCount(2);
});

it('sends multipart data', function (array $data, array $expectedParts) {
    $this->factory->fake();

    $this->factory->asMultipart()->post('http://foo.com/multipart', $data);

    $request = $this->factory->recorded()->first()[0];
    expect($request->url())->toBe('http://foo.com/multipart')
        ->and($request->header('Content-Type')[0])->toStartWith('multipart')
        ->and($request->data())->toBe($expectedParts);
})->with([
    'extended parameters with a custom header' => [
        [['name' => 'foo', 'contents' => 'data', 'headers' => ['X-Test-Header' => 'foo']]],
        [['name' => 'foo', 'contents' => 'data', 'headers' => ['X-Test-Header' => 'foo']]],
    ],
    'simplified parameters' => [
        ['foo' => 'bar'],
        [['name' => 'foo', 'contents' => 'bar']],
    ],
    'mixed simplified and extended parameters' => [
        [
            'foo' => 'bar',
            ['name' => 'foobar', 'contents' => 'data', 'headers' => ['X-Test-Header' => 'foo']],
        ],
        [
            ['name' => 'foo', 'contents' => 'bar'],
            ['name' => 'foobar', 'contents' => 'data', 'headers' => ['X-Test-Header' => 'foo']],
        ],
    ],
]);

it('attaches a file to a multipart request', function () {
    $this->factory->fake();

    $this->factory->attach('foo', 'data', 'file.txt', ['X-Test-Header' => 'foo'])
        ->post('http://foo.com/file');

    $this->factory->assertSent(fn (Request $request) => $request->url() === 'http://foo.com/file'
        && $request->isMultipart()
        && $request[0]['name'] === 'foo'
        && $request->hasFile('foo', 'data', 'file.txt'));
});

it('sends a bearer token', function () {
    $this->factory->fake();

    $this->factory->withToken('token')->post('http://foo.com/json');

    $this->factory->assertSent(fn (Request $request) => $request->url() === 'http://foo.com/json'
        && $request->hasHeader('Authorization', 'Bearer token'));
});

it('returns queued responses in order and throws when the sequence is exhausted', function () {
    $this->factory->fake([
        '*' => $this->factory->sequence()
            ->push('Ok', 201)
            ->push(['fact' => 'Cats are great!'])
            ->pushFile(__DIR__.'/../fixtures/test.txt')
            ->pushStatus(403),
    ]);

    $response = $this->factory->get('https://example.com');
    expect($response->body())->toBe('Ok')
        ->and($response->status())->toBe(201);

    $response = $this->factory->get('https://example.com');
    expect($response->json())->toBe(['fact' => 'Cats are great!'])
        ->and($response->status())->toBe(200);

    $response = $this->factory->get('https://example.com');
    expect($response->body())->toBe("This is a story about something that happened long ago when your grandfather was a child.\n")
        ->and($response->status())->toBe(200);

    $response = $this->factory->get('https://example.com');
    expect($response->body())->toBe('')
        ->and($response->status())->toBe(403);

    expect(fn () => $this->factory->get('https://example.com'))->toThrow(OutOfBoundsException::class);
});

it('allows further requests when the sequence is configured not to fail when empty', function () {
    $this->factory->fake([
        '*' => $this->factory->sequence()->dontFailWhenEmpty()->push('Ok'),
    ]);

    expect($this->factory->get('https://laravel.com')->body())->toBe('Ok')
        ->and($this->factory->get('https://laravel.com')->ok())->toBeTrue();
});

it('confirms that all queued responses were consumed', function () {
    $this->factory->fake([
        '*' => $this->factory->sequence()->push('1')->push('2'),
    ]);

    $this->factory->get('https://example.com');
    $this->factory->get('https://example.com');

    $this->factory->assertSequencesAreEmpty();
});

it('fakes a sequence of status codes', function () {
    $this->factory->fakeSequence()->pushStatus(201)->pushStatus(301);

    expect($this->factory->get('https://example.com')->status())->toBe(201)
        ->and($this->factory->get('https://example.com')->status())->toBe(301);
});

it('exposes the configured cookies on the response', function () {
    $this->factory->fakeSequence()->pushStatus(200);

    $response = $this->factory->withCookies(['foo' => 'bar'], 'https://laravel.com')
        ->get('https://laravel.com');

    $cookies = $response->cookies()->toArray();
    expect($cookies)->toHaveCount(1)
        ->and($cookies[0]['Name'])->toBe('foo')
        ->and($cookies[0]['Value'])->toBe('bar')
        ->and($cookies[0]['Domain'])->toBe('https://laravel.com');
});

it('sends GET requests with the expected URL and query parameters', function (
    array $arguments,
    string $expectedUrl,
    array $parameters,
    array $missing = []
) {
    $this->factory->fake();

    $this->factory->get(...$arguments);

    $request = $this->factory->recorded()->first()[0];
    expect($request->url())->toBe($expectedUrl);
    foreach ($parameters as $key => $value) {
        expect($request[$key])->toBe($value);
    }
    foreach ($missing as $key) {
        expect(isset($request[$key]))->toBeFalse();
    }
})->with([
    'query passed as an array' => [
        ['http://foo.com/get', ['foo' => 'bar']],
        'http://foo.com/get?foo=bar',
        ['foo' => 'bar'],
    ],
    'query passed as a string' => [
        ['http://foo.com/get', 'foo=bar'],
        'http://foo.com/get?foo=bar',
        ['foo' => 'bar'],
    ],
    'query already in the URL' => [
        ['http://foo.com/get?foo=bar&page=1'],
        'http://foo.com/get?foo=bar&page=1',
        ['foo' => 'bar', 'page' => '1'],
    ],
    'semicolons in the URL are neither encoded nor treated as separators' => [
        ['http://foo.com/get?foo;bar;1;5;10&page=1'],
        'http://foo.com/get?foo;bar;1;5;10&page=1',
        ['page' => '1'],
        ['foo', 'bar'],
    ],
    'array replaces the existing query' => [
        ['http://foo.com/get?foo=bar&page=1', ['hello' => 'world']],
        'http://foo.com/get?hello=world',
        ['hello' => 'world'],
    ],
    'semicolons and spaces in an array key are encoded' => [
        ['http://foo.com/get', ['foo;bar; space test' => 'laravel']],
        'http://foo.com/get?foo%3Bbar%3B%20space%20test=laravel',
        ['foo;bar; space test' => 'laravel'],
    ],
]);

it('matches request headers', function ($headers) {
    $this->factory->fake();

    $this->factory->withHeaders([
        'X-Test-Header' => 'foo',
        'X-Test-ArrayHeader' => ['bar', 'baz'],
    ])->post('http://foo.com/json');

    $this->factory->assertSent(fn (Request $request) => $request->url() === 'http://foo.com/json'
        && $request->hasHeaders($headers));
})->with([
    'multiple header names and values' => [[
        'X-Test-Header' => 'foo',
        'X-Test-ArrayHeader' => ['bar', 'baz'],
    ]],
    'a single header name' => ['X-Test-Header'],
]);

it('writes a fake response to a file using the sink option', function () {
    $this->factory->fakeSequence()->push('abc123');
    $destination = sys_get_temp_dir().'/laravel-http-'.bin2hex(random_bytes(16)).'.txt';

    try {
        $this->factory->withOptions(['sink' => $destination])->get('https://example.com');

        expect($destination)->toBeFile()
            ->and(file_get_contents($destination))->toBe('abc123');
    } finally {
        if (is_file($destination)) {
            unlink($destination);
        }
    }
});

it('writes a fake response to a stream and rewinds it', function () {
    $this->factory->fakeSequence()->push('abc123');
    $resource = fopen('php://temp', 'w+');

    try {
        $this->factory->sink($resource)->get('https://example.com');

        expect(ftell($resource))->toBe(0)
            ->and(stream_get_contents($resource))->toBe('abc123');
    } finally {
        fclose($resource);
    }
});

it('writes the matching path stub to the sink instead of the fallback', function () {
    $this->factory->fake([
        'foo.com/*' => ['page' => 'foo'],
        '*' => ['page' => 'fallback'],
    ]);
    $resource = fopen('php://temp', 'w+');

    try {
        $this->factory->sink($resource)->get('http://foo.com/test');

        expect(stream_get_contents($resource))->toBe(json_encode(['page' => 'foo']));
    } finally {
        fclose($resource);
    }
});
