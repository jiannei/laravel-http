<h1 align="center">laravel-http</h1>

<p align="center">在 Laravel 5–13 中使用 Laravel 13 风格的 HTTP 客户端。</p>

<p align="center">
  <a href="https://github.com/jiannei/laravel-http/actions/workflows/test.yml"><img src="https://github.com/jiannei/laravel-http/actions/workflows/test.yml/badge.svg" alt="测试状态"></a>
  <a href="https://packagist.org/packages/jiannei/laravel-http"><img src="https://img.shields.io/packagist/v/jiannei/laravel-http" alt="最新稳定版"></a>
  <a href="https://packagist.org/packages/jiannei/laravel-http"><img src="https://img.shields.io/packagist/dt/jiannei/laravel-http" alt="累计下载量"></a>
  <a href="composer.json"><img src="https://img.shields.io/badge/PHP-7.x%20%7C%208.x-777BB4" alt="PHP 7.x 或 8.x"></a>
  <a href="composer.json"><img src="https://img.shields.io/badge/Laravel-5.x--13.x-FF2D20" alt="Laravel 5.x–13.x"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-blue" alt="MIT 许可证"></a>
</p>

<p align="center">
  <a href="README.md">简体中文</a> | <a href="README-EN.md">English</a>
</p>

## 安装

需要 PHP 7.x 或 8.x（启用 JSON 扩展）及 Laravel 5.0–13.x。

```shell
composer require jiannei/laravel-http
```

请勿为安装本包而降级依赖或关闭 Composer 的安全检查。

## 配置

**Laravel 5.5 及以上版本**默认自动发现服务提供者，无需发布配置。

**Laravel 5.0–5.4 或禁用了自动发现的项目**需要手动注册服务提供者。将以下条目加入 `config/app.php` 的 `providers` 数组。如果项目使用 `bootstrap/providers.php`，则加入该文件返回的数组。

```php
Jiannei\LaravelHttp\Providers\LaravelServiceProvider::class,
```

## 使用

导入本包的 `Http` 门面，获取 ID 为 1 的用户信息。

```php
use Jiannei\LaravelHttp\Support\Facades\Http;

$response = Http::get('https://jsonplaceholder.typicode.com/users/1');

$status = $response->status(); // 200
$name = $response->json('name'); // Leanne Graham
```

本包不会覆盖 Laravel 原生的 `Http` 门面。更多用法可参考 [Laravel HTTP 客户端文档](https://laravel.com/docs/13.x/http-client)。

## 示例

以下示例均使用上面导入的 `Http` 门面。

> [JSONPlaceholder](https://jsonplaceholder.typicode.com/) 和 [HTTPBin](https://httpbin.org/) 是公共测试服务，请勿发送真实令牌、敏感数据或私有文件。

### GET 请求

将查询参数作为第二个参数传入，按 `userId` 筛选文章。

```php
$posts = Http::get('https://jsonplaceholder.typicode.com/posts', ['userId' => 1])->json();
```

### POST 请求

`post()` 默认以 JSON 格式发送数据。JSONPlaceholder 会返回新文章的 ID，但不会保存文章。

```php
$response = Http::post('https://jsonplaceholder.typicode.com/posts', [
    'title' => 'Hello Laravel',
    'body' => 'Hello World',
    'userId' => 1,
]);

$id = $response->json('id'); // 101
```

### 表单请求

使用 `asForm()` 以 `application/x-www-form-urlencoded` 格式提交表单。

```php
$response = Http::asForm()->post('https://httpbin.org/post', ['name' => 'Ada']);

$name = $response->json('form.name'); // Ada
```

### 自定义请求头

使用 `withHeaders()` 设置首选语言，从 HTTPBin 的响应中查看收到的请求头。

```php
$response = Http::withHeaders(['Accept-Language' => 'zh-CN'])
    ->get('https://httpbin.org/headers');

$language = $response->json('headers.Accept-Language'); // zh-CN
```

### 身份认证

`withToken()` 自动添加 `Bearer` 前缀。HTTPBin 只检查请求格式，不验证令牌的有效性。

```php
$response = Http::withToken('demo-token')->get('https://httpbin.org/bearer');

$authenticated = $response->json('authenticated'); // true
```

### 超时与重试

每次请求超时为 10 秒，最多尝试 3 次，间隔 100 毫秒。该接口始终返回 503，将 `retry()` 的第四个参数设为 `false`，即可在重试耗尽后读取最后一次 HTTP 响应。

```php
$response = Http::timeout(10)
    ->retry(3, 100, null, false)
    ->get('https://httpbin.org/status/503');

$status = $response->status(); // 503
```

### 响应处理

`successful()` 判断状态码是否为 2xx，`failed()` 判断是否为 4xx 或 5xx。

```php
$response = Http::get('https://jsonplaceholder.typicode.com/users/1');

if ($response->successful()) {
    $city = $response->json('address.city'); // Gwenborough
} elseif ($response->failed()) {
    $message = $response->json('message', 'Request failed');
}
```

### 异常处理

默认情况下，4xx 和 5xx 响应不会抛出异常。调用 `throw()` 可在收到这些响应时抛出 `RequestException`。

```php
use Jiannei\LaravelHttp\Client\RequestException;

try {
    Http::get('https://httpbin.org/status/404')->throw();
} catch (RequestException $e) {
    $status = $e->response->status(); // 404
}
```

### 文件上传

将 CSV 内容直接传给 `attach()`，无需准备本地文件。

```php
$response = Http::attach('file', "name\nAda\n", 'users.csv')
    ->post('https://httpbin.org/post');

$contents = $response->json('files.file'); // "name\nAda\n"
```

### 并发请求

使用 `pool()` 同时获取用户信息和该用户的文章，按名称读取结果。连接失败时，对应的结果可能是异常对象。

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

### 模拟请求

在 PHPUnit 或 Pest 测试中，使用 `fake()` 模拟响应，用 `assertSent()` 验证请求。`preventStrayRequests()` 会阻止未匹配的请求访问外网。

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
