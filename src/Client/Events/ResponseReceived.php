<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client\Events;

use Jiannei\LaravelHttp\Client\Request;
use Jiannei\LaravelHttp\Client\Response;

class ResponseReceived
{
    /** @var Request */
    public $request;

    /** @var Response */
    public $response;

    public function __construct(Request $request, Response $response)
    {
        $this->request = $request;
        $this->response = $response;
    }
}
