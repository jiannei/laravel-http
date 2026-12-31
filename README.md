<h1 align="center">laravel-http</h1>

<p align="center">在 Laravel 5 和 6 中使用 Laravel 7 的 HTTP 客户端。</p>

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

需要 PHP 7.x 或 8.x、JSON 扩展和 Laravel 5.0–13。

```shell
composer require jiannei/laravel-http "^1.0"
```

支持旧项目锁文件中的 Guzzle 6.5.8 和 `guzzlehttp/psr7` 1.9.0。这两个版本都有已知安全公告，请勿为了安装本包而降级依赖或关闭 Composer 的安全检查。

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

**在 Pest 测试中模拟重试**。首次请求返回 503，100 毫秒后重试成功，不会访问外网。

```php
it('重试后返回用户', function () {
    Http::fakeSequence()->pushStatus(503)->push(['id' => 42, 'name' => 'Ada']);

    $user = Http::retry(2, 100)->get('https://api.example.test/users/42')->json();

    expect($user['id'])->toBe(42);
    Http::assertSentCount(2);
});
```

## 运行测试

本仓库的 [Pest](https://pestphp.com/) 测试需要 PHP 7.4 及以上版本，推荐 PHP 8.4+。应用使用本包无需安装 Pest。

```shell
composer install
composer test
composer test -- tests/Unit/PendingRequestTest.php
```

所有 Laravel 版本都通过 Pest 测试。CI 将被测应用以 `--no-dev` 独立安装，使用目标 PHP 运行应用，避免旧版 Laravel 与 Pest 的依赖冲突。本地复测时，将 `LARAVEL_HTTP_TEST_APP` 指向已安装本包的独立应用目录，`LARAVEL_HTTP_TEST_PHP` 指向该应用的 PHP 可执行文件，然后运行：

```shell
composer test -- tests/Feature/TransportTest.php
composer test -- tests/Integration/FrameworkTest.php
```

启用 PCOV 或 Xdebug 的覆盖率模式后，可用 `composer test-coverage` 查看覆盖率，或用 `composer test-coverage-html` 在 `coverage/` 生成 HTML 报告。
