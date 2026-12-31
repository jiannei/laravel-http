<h1 align="center">laravel-http</h1>

<p align="center">One HTTP client API for Laravel 5–13, aligned with Laravel 13.50.0.</p>

<p align="center">
  <a href="https://github.com/jiannei/laravel-http/actions/workflows/test.yml"><img src="https://github.com/jiannei/laravel-http/actions/workflows/test.yml/badge.svg" alt="Test status"></a>
  <a href="https://packagist.org/packages/jiannei/laravel-http"><img src="https://img.shields.io/packagist/v/jiannei/laravel-http" alt="Latest stable version"></a>
  <a href="https://packagist.org/packages/jiannei/laravel-http"><img src="https://img.shields.io/packagist/dt/jiannei/laravel-http" alt="Total downloads"></a>
  <a href="composer.json"><img src="https://img.shields.io/badge/PHP-7.x%20%7C%208.x-777BB4" alt="PHP 7.x or 8.x"></a>
  <a href="composer.json"><img src="https://img.shields.io/badge/Laravel-5.x--13.x-FF2D20" alt="Laravel 5.x–13.x"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-blue" alt="MIT license"></a>
</p>

<p align="center">
  <a href="README.md">简体中文</a> | <a href="README-EN.md">English</a>
</p>

## Installation

Requires PHP 7.x or 8.x with the JSON extension and Laravel 5.0–13.

```shell
composer require jiannei/laravel-http
```

Existing projects can keep Guzzle 6.5.8 and `guzzlehttp/psr7` 1.9.0 in their lock files. Both versions have known security advisories. Do not downgrade dependencies or disable Composer's security checks to install this package.

## Configuration

Laravel 5.5 and later discover the service provider by default. There is no configuration to publish.

On Laravel 5.0–5.4 or with package discovery disabled, add `Jiannei\LaravelHttp\Providers\LaravelServiceProvider::class` to the `providers` array in `config/app.php`. If your application uses `bootstrap/providers.php`, add it to the array that file returns instead.

## Usage

Import the package’s `Http` facade and replace `https://api.example.test` with your API’s base URL.

```php
use Jiannei\LaravelHttp\Support\Facades\Http;

$response = Http::get('https://api.example.test/users', ['page' => 1]);

$status = $response->status();
$users = $response->json();
```

The default request and connection timeouts are 30 and 10 seconds. A 4xx or 5xx response does not throw by default. Use `$response->failed()` to check for an error or `$response->throw()` to raise an exception. `retry([100, 200])` makes up to three attempts. `retry(3, 100, null, false)` returns the last HTTP response on exhaustion, but synchronous connection failures still throw `ConnectionException`. Exceptions may contain response bodies, so check logs for sensitive data.

## Working with Laravel's native client

This package works alongside Laravel's native HTTP client without replacing its facade, events or container bindings. You can keep using the package without changing imports when you upgrade Laravel.

To run the request, retry and pool examples on this page with Laravel 13.50.0's native client, change the `use` imports as shown below. Update both application code and tests: `Http::fake()` on one client does not intercept requests sent by the other.

| Package | Laravel |
| --- | --- |
| `Jiannei\LaravelHttp\Support\Facades\Http` | `Illuminate\Support\Facades\Http` |
| `Jiannei\LaravelHttp\Client\…` | `Illuminate\Http\Client\…` |

- To expand templates with `withUrlParameters()`, install `guzzlehttp/uri-template:^2.0` with Composer 2. Otherwise, expansion throws `LogicException` before sending rather than falling back to Guzzle 6's built-in implementation. Ordinary URLs need no extra dependency.
- `Request::uri()` requires `Illuminate\Support\Uri` and `league/uri`; use `url()` otherwise. `batch()->defer()` requires the host's deferred callback lifecycle.
- `async()`, `pool()` and `batch()` use Guzzle promises. Actual concurrency depends on the transport. Configure credentials on each pool request and access results by key. Connection failures can produce exception objects. Cancelling a built promise does not guarantee that an in-flight request or later retries will stop.

The following safeguards are specific to this package. Do not assume the native client behaves the same way:

- In tests, call `Http::preventStrayRequests()` and use `Http::response([])` for an empty JSON array. This package also treats a bare `[]` URL fake as a response. With fakes or network restrictions enabled, each redirect is checked against the rules. Custom handlers must honor Guzzle's `allow_redirects` option.
- Switching authentication methods clears stale credentials. When you reuse a `PendingRequest`, each async send captures its credentials, `withCookies()` values and callbacks before `wait()`. You still manage custom cookie jars and shared streams.
- With multiple attempts configured, uploads replay from each stream's initial offset. If you also set `sink`, Guzzle buffers each attempt even with `stream=true`. Only a complete response from the final attempt reaches the destination, including HTTP error bodies. This requires the transport to report interrupted transfers. Older Guzzle `StreamHandler` versions may miss an early end of body.
- Calling `wait()` or `buildPromise()` again while the same async request is being built throws `LogicException` instead of sending it twice.

## Examples

**Create a user with a Bearer token.** By default, `post()` sends data as JSON.

```php
$user = Http::withToken($token)
    ->post('https://api.example.test/users', ['name' => 'Ada'])
    ->throw()
    ->json();
```

**Simulate a retry in a Pest test.** The first request returns 503. The retry succeeds after 100 milliseconds without accessing the network.

```php
it('returns the user after a retry', function () {
    Http::fakeSequence()->pushStatus(503)->push(['id' => 42, 'name' => 'Ada']);

    $user = Http::retry(2, 100)->get('https://api.example.test/users/42')->json();

    expect($user['id'])->toBe(42);
    Http::assertSentCount(2);
});
```

**Limit concurrency and read results by name.** Handle responses and exceptions separately.

```php
use Jiannei\LaravelHttp\Client\Pool;
use Jiannei\LaravelHttp\Client\Response;
use Jiannei\LaravelHttp\Support\Facades\Http;

$results = Http::pool(function (Pool $pool) {
    $pool->as('user')->get('https://api.example.test/users/42');
    $pool->as('orders')->get('https://api.example.test/users/42/orders');
}, 2);

if ($results['user'] instanceof Response) {
    $name = $results['user']->throw()->json('data.name', 'unknown');
}
```

## Running the tests

This repository's [Pest](https://pestphp.com/) suite requires PHP 7.4 or later. PHP 8.4+ is recommended. Applications using this package do not need Pest.

```shell
composer install
composer test
composer test -- tests/Unit/PendingRequestTest.php
```

Pest runs the tests for every Laravel version. CI installs the application separately with `--no-dev` and runs it on its target PHP version to avoid dependency conflicts with Pest. To reproduce this locally, set `LARAVEL_HTTP_TEST_APP` to the separate application's directory and `LARAVEL_HTTP_TEST_PHP` to its PHP executable, then run:

```shell
composer test -- tests/Feature/TransportTest.php
composer test -- tests/Integration/FrameworkTest.php
```

Native comparison requires two isolated `--no-dev` installations. Follow the [CI `parity` job](.github/workflows/test.yml) to set `LARAVEL_HTTP_TEST_APP` (package only) and `LARAVEL_HTTP_NATIVE_APP` (Laravel `v13.50.0` only), then run `composer test -- tests/Integration/ParityTest.php`.

With PCOV or Xdebug coverage enabled, use `composer test-coverage` for a terminal report or `composer test-coverage-html` to generate an HTML report in `coverage/`.
