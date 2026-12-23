<h1 align="center">laravel-http</h1>

<p align="center">在 Laravel 5 和 6 中使用 Laravel 7 的 HTTP 客户端。</p>

<p align="center">
  <a href="README.md">简体中文</a> | <a href="README-EN.md">English</a>
</p>

## 安装

需要 PHP 7.x 或 8.x、JSON 扩展和 Laravel 5.0–13。

```shell
composer require jiannei/laravel-http "^1.0"
```

## 配置

Laravel 5.5 及以上版本默认自动发现服务提供者，无需发布配置。

如果使用 Laravel 5.0–5.4 或禁用了自动发现，请将 `Jiannei\LaravelHttp\Providers\LaravelServiceProvider::class` 加入 `config/app.php` 的 `providers` 数组。新版项目若使用 `bootstrap/providers.php`，则加入该文件返回的数组。

## 使用

导入本包的 `Http` 门面，将示例中的 `https://api.example.test` 换成实际接口地址。

```php
use Jiannei\LaravelHttp\Support\Facades\Http;

$response = Http::get('https://api.example.test/users', ['page' => 1]);

$status = $response->status();
$users = $response->json();
```

默认情况下，4xx 和 5xx 响应不会抛出异常。可用 `$response->failed()` 判断请求是否失败，或用 `$response->throw()` 抛出异常。

## 示例

**携带 Bearer 令牌创建用户**。`post()` 默认以 JSON 格式发送数据。

```php
$user = Http::withToken($token)
    ->post('https://api.example.test/users', ['name' => 'Ada'])
    ->throw()
    ->json();
```

**在 PHPUnit 测试中模拟重试**。首次请求返回 503，100 毫秒后重试成功，不会访问外网。

```php
Http::fakeSequence()->pushStatus(503)->push(['id' => 42, 'name' => 'Ada']);

$user = Http::retry(2, 100)->get('https://api.example.test/users/42')->json();

Http::assertSentCount(2);
```
