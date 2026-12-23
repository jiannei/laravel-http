<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v7.30.7 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

class RequestException extends HttpClientException
{
    /**
     * The response instance.
     *
     * @var Response
     */
    public $response;

    /**
     * Create a new exception instance.
     *
     * @return void
     */
    public function __construct(Response $response)
    {
        $status = $response->status();

        parent::__construct("HTTP request returned status code {$status}.", $status);

        $this->response = $response;
    }
}
