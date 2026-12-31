<?php

use Jiannei\LaravelHttp\Client\Factory;
use Symfony\Component\Process\Process;

uses()->beforeEach(function () {
    $this->factory = (new Factory)->preventStrayRequests();
})->in('Unit');

// The consumer can run an older PHP and must never inherit Pest's autoloader.
function runHttpFixture(string $fixture, string ...$arguments): array
{
    $process = new Process([
        getenv('LARAVEL_HTTP_TEST_PHP') ?: PHP_BINARY,
        __DIR__.'/fixtures/'.$fixture.'.php',
        ...$arguments,
    ], getenv('LARAVEL_HTTP_TEST_APP') ?: dirname(__DIR__));

    $process->setTimeout(15)->mustRun();

    return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
}
