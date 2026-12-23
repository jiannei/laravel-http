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

use Illuminate\Support\Str;
use Jiannei\LaravelHttp\Client\Factory;
use Jiannei\LaravelHttp\Client\Request;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;

class HttpClientTest extends TestCase
{
    public function testStubbedResponsesAreReturnedAfterFaking()
    {
        $factory = new Factory;
        $factory->fake();

        $response = $factory->post('http://laravel.com/test-missing-page');

        $this->assertTrue($response->ok());
    }

    public function testResponseBodyCasting()
    {
        $factory = new Factory;
        $factory->fake([
            '*' => ['result' => ['foo' => 'bar']],
        ]);

        $response = $factory->get('http://foo.com/api');

        $this->assertSame('{"result":{"foo":"bar"}}', $response->body());
        $this->assertSame('{"result":{"foo":"bar"}}', (string) $response);
        $this->assertTrue(is_array($response->json()));
        $this->assertSame(['foo' => 'bar'], $response->json()['result']);
        $this->assertSame(['foo' => 'bar'], $response['result']);
        $this->assertTrue(is_object($response->object()));
        $this->assertSame('bar', $response->object()->result->foo);
    }

    public function testUrlsCanBeStubbedByPath()
    {
        $factory = new Factory;
        $factory->fake([
            'foo.com/*' => ['page' => 'foo'],
            'bar.com/*' => ['page' => 'bar'],
            '*' => ['page' => 'fallback'],
        ]);

        $fooResponse = $factory->post('http://foo.com/test');
        $barResponse = $factory->post('http://bar.com/test');
        $fallbackResponse = $factory->post('http://fallback.com/test');

        $this->assertSame('foo', $fooResponse['page']);
        $this->assertSame('bar', $barResponse['page']);
        $this->assertSame('fallback', $fallbackResponse['page']);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/test'
                && $request->hasHeader('Content-Type', 'application/json');
        });
    }

    public function testCanSendJsonData()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json', [
            'name' => 'Taylor',
        ]);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->hasHeader('X-Test-Header', 'foo')
                && $request->hasHeader('X-Test-ArrayHeader', ['bar', 'baz'])
                && $request['name'] === 'Taylor';
        });
    }

    public function testCanSendFormData()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->asForm()->post('http://foo.com/form', [
            'name' => 'Taylor',
            'title' => 'Laravel Developer',
        ]);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
                && $request['name'] === 'Taylor';
        });
    }

    public function testSpecificRequestIsNotBeingSent()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->post('http://foo.com/form', [
            'name' => 'Taylor',
        ]);

        $factory->assertNotSent(function (Request $request) {
            return $request->url() === 'http://foo.com/form'
                && $request['name'] === 'Peter';
        });
    }

    public function testNoRequestIsNotBeingSent()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->assertNothingSent();
    }

    public function testRequestCount()
    {
        $factory = new Factory;
        $factory->fake();
        $factory->assertSentCount(0);

        $factory->post('http://foo.com/form', [
            'name' => 'Taylor',
        ]);

        $factory->assertSentCount(1);

        $factory->post('http://foo.com/form', [
            'name' => 'Jim',
        ]);

        $factory->assertSentCount(2);
    }

    public function testCanSendMultipartData()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->asMultipart()->post('http://foo.com/multipart', [
            [
                'name' => 'foo',
                'contents' => 'data',
                'headers' => ['X-Test-Header' => 'foo'],
            ],
        ]);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'foo';
        });
    }

    public function testFilesCanBeAttached()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->attach('foo', 'data', 'file.txt', ['X-Test-Header' => 'foo'])
            ->post('http://foo.com/file');

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/file'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'foo'
                && $request->hasFile('foo', 'data', 'file.txt');
        });
    }

    public function testCanSendMultipartDataWithSimplifiedParameters()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->asMultipart()->post('http://foo.com/multipart', [
            'foo' => 'bar',
        ]);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'foo'
                && $request[0]['contents'] === 'bar';
        });
    }

    public function testCanSendMultipartDataWithBothSimplifiedAndExtendedParameters()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->asMultipart()->post('http://foo.com/multipart', [
            'foo' => 'bar',
            [
                'name' => 'foobar',
                'contents' => 'data',
                'headers' => ['X-Test-Header' => 'foo'],
            ],
        ]);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/multipart'
                && Str::startsWith($request->header('Content-Type')[0], 'multipart')
                && $request[0]['name'] === 'foo'
                && $request[0]['contents'] === 'bar'
                && $request[1]['name'] === 'foobar'
                && $request[1]['contents'] === 'data'
                && $request[1]['headers']['X-Test-Header'] === 'foo';
        });
    }

    public function testItCanSendToken()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->withToken('token')->post('http://foo.com/json');

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeader('Authorization', 'Bearer token');
        });
    }

    public function testSequenceBuilder()
    {
        $factory = new Factory;
        $factory->fake([
            '*' => $factory->sequence()
                ->push('Ok', 201)
                ->push(['fact' => 'Cats are great!'])
                ->pushFile(__DIR__.'/../fixtures/test.txt')
                ->pushStatus(403),
        ]);

        $response = $factory->get('https://example.com');
        $this->assertSame('Ok', $response->body());
        $this->assertSame(201, $response->status());

        $response = $factory->get('https://example.com');
        $this->assertSame(['fact' => 'Cats are great!'], $response->json());
        $this->assertSame(200, $response->status());

        $response = $factory->get('https://example.com');
        $this->assertSame("This is a story about something that happened long ago when your grandfather was a child.\n", $response->body());
        $this->assertSame(200, $response->status());

        $response = $factory->get('https://example.com');
        $this->assertSame('', $response->body());
        $this->assertSame(403, $response->status());

        $this->expectException(OutOfBoundsException::class);

        $factory->get('https://example.com');
    }

    public function testSequenceBuilderCanKeepGoingWhenEmpty()
    {
        $factory = new Factory;
        $factory->fake([
            '*' => $factory->sequence()
                ->dontFailWhenEmpty()
                ->push('Ok'),
        ]);

        $response = $factory->get('https://laravel.com');
        $this->assertSame('Ok', $response->body());

        // The sequence is empty, but it should not fail.
        $factory->get('https://laravel.com');
    }

    public function testAssertSequencesAreEmpty()
    {
        $factory = new Factory;
        $factory->fake([
            '*' => $factory->sequence()
                ->push('1')
                ->push('2'),
        ]);

        $factory->get('https://example.com');
        $factory->get('https://example.com');

        $factory->assertSequencesAreEmpty();
    }

    public function testFakeSequence()
    {
        $factory = new Factory;
        $factory->fakeSequence()
            ->pushStatus(201)
            ->pushStatus(301);

        $this->assertSame(201, $factory->get('https://example.com')->status());
        $this->assertSame(301, $factory->get('https://example.com')->status());
    }

    public function testWithCookies()
    {
        $factory = new Factory;
        $factory->fakeSequence()->pushStatus(200);

        $response = $factory->withCookies(
            ['foo' => 'bar'], 'https://laravel.com'
        )->get('https://laravel.com');

        $this->assertCount(1, $response->cookies()->toArray());

        $responseCookie = $response->cookies()->toArray()[0];

        $this->assertSame('foo', $responseCookie['Name']);
        $this->assertSame('bar', $responseCookie['Value']);
        $this->assertSame('https://laravel.com', $responseCookie['Domain']);
    }

    public function testGetWithArrayQueryParam()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->get('http://foo.com/get', ['foo' => 'bar']);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar'
                && $request['foo'] === 'bar';
        });
    }

    public function testGetWithStringQueryParam()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->get('http://foo.com/get', 'foo=bar');

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar'
                && $request['foo'] === 'bar';
        });
    }

    public function testGetWithQuery()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->get('http://foo.com/get?foo=bar&page=1');

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo=bar&page=1'
                && $request['foo'] === 'bar'
                && $request['page'] === '1';
        });
    }

    public function testGetWithQueryWontEncode()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->get('http://foo.com/get?foo;bar;1;5;10&page=1');

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo;bar;1;5;10&page=1'
                && ! isset($request['foo'])
                && ! isset($request['bar'])
                && $request['page'] === '1';
        });
    }

    public function testGetWithArrayQueryParamOverwrites()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->get('http://foo.com/get?foo=bar&page=1', ['hello' => 'world']);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?hello=world'
                && $request['hello'] === 'world';
        });
    }

    public function testGetWithArrayQueryParamEncodes()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->get('http://foo.com/get', ['foo;bar; space test' => 'laravel']);

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/get?foo%3Bbar%3B%20space%20test=laravel'
                && $request['foo;bar; space test'] === 'laravel';
        });
    }

    public function testCanConfirmManyHeaders()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json');

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders([
                    'X-Test-Header' => 'foo',
                    'X-Test-ArrayHeader' => ['bar', 'baz'],
                ]);
        });
    }

    public function testCanConfirmManyHeadersUsingAString()
    {
        $factory = new Factory;
        $factory->fake();

        $factory->withHeaders([
            'X-Test-Header' => 'foo',
            'X-Test-ArrayHeader' => ['bar', 'baz'],
        ])->post('http://foo.com/json');

        $factory->assertSent(function (Request $request) {
            return $request->url() === 'http://foo.com/json'
                && $request->hasHeaders('X-Test-Header');
        });
    }

    public function testSinkToFile()
    {
        $factory = new Factory;
        $factory->fakeSequence()->push('abc123');

        $destination = sys_get_temp_dir().'/laravel-http-'.bin2hex(random_bytes(16)).'.txt';

        try {
            $factory->withOptions(['sink' => $destination])->get('https://example.com');

            $this->assertFileExists($destination);
            $this->assertSame('abc123', file_get_contents($destination));
        } finally {
            if (is_file($destination)) {
                unlink($destination);
            }
        }
    }

    public function testSinkToResource()
    {
        $factory = new Factory;
        $factory->fakeSequence()->push('abc123');

        $resource = fopen('php://temp', 'w+');

        try {
            $factory->sink($resource)->get('https://example.com');

            $this->assertSame(0, ftell($resource));
            $this->assertSame('abc123', stream_get_contents($resource));
        } finally {
            fclose($resource);
        }
    }

    public function testSinkWhenStubbedByPath()
    {
        $factory = new Factory;
        $factory->fake([
            'foo.com/*' => ['page' => 'foo'],
            '*' => ['page' => 'fallback'],
        ]);

        $resource = fopen('php://temp', 'w+');

        try {
            $factory->sink($resource)->get('http://foo.com/test');

            $this->assertSame(json_encode(['page' => 'foo']), stream_get_contents($resource));
        } finally {
            fclose($resource);
        }
    }
}
