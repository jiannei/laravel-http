<h1 align="center">laravel-http</h1>

<p align="center">在 Laravel 5–13 中使用统一的 HTTP 客户端 API，对齐 Laravel 13.50.0。</p>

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
composer require jiannei/laravel-http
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

默认请求超时 30 秒，连接超时 10 秒。4xx 和 5xx 默认返回响应，可用 `$response->failed()` 判断失败或用 `$response->throw()` 抛出异常。`retry([100, 200])` 最多尝试三次；`retry(3, 100, null, false)` 耗尽后返回最后的 HTTP 响应，但同步连接失败仍抛出 `ConnectionException`。异常消息可能包含响应正文，记录日志前请检查敏感字段。

## 与 Laravel 原生客户端配合使用

本包可以与 Laravel 原生 HTTP 客户端共存，不会覆盖原生门面、事件或容器绑定。升级 Laravel 时可以继续使用本包，无需更改导入。

本页的请求、重试和并发池示例只需按下表替换 `use` 导入，即可切换到 Laravel 13.50.0 的原生客户端。请同步更新业务代码和测试，因为一个客户端的 `Http::fake()` 不会拦截另一个客户端发出的请求。

| 本包 | Laravel 原生 |
| --- | --- |
| `Jiannei\LaravelHttp\Support\Facades\Http` | `Illuminate\Support\Facades\Http` |
| `Jiannei\LaravelHttp\Client\…` | `Illuminate\Http\Client\…` |

- `withUrlParameters()` 展开模板需要用 Composer 2 安装 `guzzlehttp/uri-template:^2.0`。缺少该能力时在发送前抛出 `LogicException`，不回退到 Guzzle 6 内置实现。普通 URL 无需安装。
- `Request::uri()` 需宿主提供 `Illuminate\Support\Uri` 和 `league/uri`，否则用 `url()`。`batch()->defer()` 需要宿主的延迟回调机制。
- `async()`、`pool()` 和 `batch()` 使用 Guzzle Promise，实际并发能力取决于传输层。请为每个池内请求单独配置认证，按键读取结果；连接失败可能返回异常对象。取消已构建的 Promise 不保证停止在途请求或后续重试。

以下是本包额外提供的保护，不要假设原生客户端行为相同：

- 测试建议先调用 `Http::preventStrayRequests()`，空 JSON 数组使用 `Http::response([])`。本包也会拦截值为 `[]` 的 URL Fake。启用 Fake 或出网限制后，每次重定向都会重新检查规则；自定义 handler 必须遵守 Guzzle 的 `allow_redirects` 选项。
- 切换认证方式时清除旧凭据。复用 `PendingRequest` 时，每次异步发送都保留当时的凭据、`withCookies()` 和回调配置，不等到 `wait()` 才读取。自定义 CookieJar 和共享流仍由调用方管理。
- 配置多次尝试后，上传流从各自的初始偏移重放。若同时指定 `sink`，即使设置了 `stream=true`，也会让 Guzzle 先缓冲每次响应，只将最后一次完整响应（包括 HTTP 错误正文）写入目标。断流保护依赖传输层报告失败；旧版 Guzzle 的 `StreamHandler` 可能无法发现正文提前结束。
- 同一个异步请求在构建期间被再次 `wait()` 或 `buildPromise()` 时，重入调用抛出 `LogicException`，不会重复发送。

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

**限制并发并按名称读取结果**。返回值可能是响应或异常，需分别处理。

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

原生行为对照另需两个依赖隔离的 `--no-dev` 环境。按 [CI 的 `parity` 任务](.github/workflows/test.yml) 设置 `LARAVEL_HTTP_TEST_APP`（仅本包）和 `LARAVEL_HTTP_NATIVE_APP`（仅 Laravel `v13.50.0`），运行 `composer test -- tests/Integration/ParityTest.php`。

启用 PCOV 或 Xdebug 的覆盖率模式后，可用 `composer test-coverage` 查看覆盖率，或用 `composer test-coverage-html` 在 `coverage/` 生成 HTML 报告。
