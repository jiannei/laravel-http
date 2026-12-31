<h1 align="center">laravel-http</h1>

<p align="center">Use the Laravel 13 HTTP client API in Laravel 5–13.</p>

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

Requires PHP 7.x or 8.x with the JSON extension and Laravel 5.0–13.x.

```shell
composer require jiannei/laravel-http
```

Do not downgrade dependencies or disable Composer's security checks to install this package.

## Configuration

**Laravel 5.5 and later** discover the service provider automatically by default. There is no configuration to publish.

**On Laravel 5.0–5.4 or with package discovery disabled**, register the service provider manually. Add the following entry to the `providers` array in `config/app.php`. If your application uses `bootstrap/providers.php`, add it to the array that file returns instead.

```php
Jiannei\LaravelHttp\Providers\LaravelServiceProvider::class,
```

## Usage

Import the package's `Http` facade and fetch the user with ID 1.

```php
use Jiannei\LaravelHttp\Support\Facades\Http;

$response = Http::get('https://jsonplaceholder.typicode.com/users/1');

$status = $response->status(); // 200
$name = $response->json('name'); // Leanne Graham
```

This package does not replace Laravel's native `Http` facade. For more examples, see the [Laravel HTTP client documentation](https://laravel.com/docs/13.x/http-client).

## Examples

All examples use the `Http` facade imported above.

> [JSONPlaceholder](https://jsonplaceholder.typicode.com/) and [HTTPBin](https://httpbin.org/) are public test services. Do not send real tokens, sensitive data, or private files.

### GET requests

Pass query parameters as the second argument to filter posts by `userId`.

```php
$posts = Http::get('https://jsonplaceholder.typicode.com/posts', ['userId' => 1])->json();
```

### POST requests

`post()` sends data as JSON by default. JSONPlaceholder returns an ID for the new post but does not save it.

```php
$response = Http::post('https://jsonplaceholder.typicode.com/posts', [
    'title' => 'Hello Laravel',
    'body' => 'Hello World',
    'userId' => 1,
]);

$id = $response->json('id'); // 101
```

### Form submissions

Use `asForm()` to submit data as `application/x-www-form-urlencoded`.

```php
$response = Http::asForm()->post('https://httpbin.org/post', ['name' => 'Ada']);

$name = $response->json('form.name'); // Ada
```

### Custom headers

Use `withHeaders()` to set the preferred language, then check the header that HTTPBin received.

```php
$response = Http::withHeaders(['Accept-Language' => 'zh-CN'])
    ->get('https://httpbin.org/headers');

$language = $response->json('headers.Accept-Language'); // zh-CN
```

### Authentication

`withToken()` adds the `Bearer` prefix automatically. HTTPBin checks the request format, not the validity of the token.

```php
$response = Http::withToken('demo-token')->get('https://httpbin.org/bearer');

$authenticated = $response->json('authenticated'); // true
```

### Timeouts and retries

Allow up to 3 attempts with a 10-second timeout per attempt and a 100-millisecond delay between attempts. This endpoint always returns 503. Pass `false` as the fourth argument to `retry()` to read the final HTTP response after all attempts fail.

```php
$response = Http::timeout(10)
    ->retry(3, 100, null, false)
    ->get('https://httpbin.org/status/503');

$status = $response->status(); // 503
```

### Handling responses

`successful()` checks for a 2xx status code. `failed()` checks for a 4xx or 5xx status code.

```php
$response = Http::get('https://jsonplaceholder.typicode.com/users/1');

if ($response->successful()) {
    $city = $response->json('address.city'); // Gwenborough
} elseif ($response->failed()) {
    $message = $response->json('message', 'Request failed');
}
```

### Handling exceptions

By default, 4xx and 5xx responses do not throw exceptions. Call `throw()` to raise a `RequestException` for these responses.

```php
use Jiannei\LaravelHttp\Client\RequestException;

try {
    Http::get('https://httpbin.org/status/404')->throw();
} catch (RequestException $e) {
    $status = $e->response->status(); // 404
}
```

### File uploads

Pass CSV content directly to `attach()` to upload a file without creating one on disk.

```php
$response = Http::attach('file', "name\nAda\n", 'users.csv')
    ->post('https://httpbin.org/post');

$contents = $response->json('files.file'); // "name\nAda\n"
```

### Concurrent requests

Use `pool()` to fetch a user and their posts concurrently. Access results by name. A connection failure can return an exception instead of a response.

```php
use Jiannei\LaravelHttp\Client\Pool;

$results = Http::pool(function (Pool $pool) {
    $pool->as('user')->get('https://jsonplaceholder.typicode.com/users/1');
    $pool->as('posts')->get('https://jsonplaceholder.typicode.com/posts', ['userId' => 1]);
}, 2);

foreach ($results as $result) {
    if ($result instanceof \Throwable) {
        throw $result;
    }
}

$user = $results['user']->throw()->json();
$posts = $results['posts']->throw()->json();
```

### Faking requests

In PHPUnit or Pest tests, use `fake()` to simulate a response and `assertSent()` to verify the request. `preventStrayRequests()` blocks unmatched requests from reaching the network.

```php
use Jiannei\LaravelHttp\Client\Request;

$url = 'https://jsonplaceholder.typicode.com/users';

Http::preventStrayRequests();
Http::fake([$url => Http::response(['id' => 42, 'name' => 'Ada'], 201)]);

$response = Http::post($url, ['name' => 'Ada']);

Http::assertSent(function (Request $request) use ($url) {
    return $request->method() === 'POST'
        && $request->url() === $url
        && $request['name'] === 'Ada';
});
```
