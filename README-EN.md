<h1 align="center">laravel-http</h1>

<p align="center">Use Laravel 7’s HTTP client in Laravel 5 and 6.</p>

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
composer require jiannei/laravel-http "^1.0"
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

By default, 4xx and 5xx responses do not throw exceptions. Use `$response->failed()` to check for an error or `$response->throw()` to raise an exception.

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

With PCOV or Xdebug coverage enabled, use `composer test-coverage` for a terminal report or `composer test-coverage-html` to generate an HTML report in `coverage/`.
