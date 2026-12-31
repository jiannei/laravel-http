<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

class BatchInProgressException extends HttpClientException
{
    public function __construct()
    {
        parent::__construct('You cannot add requests to a batch that is already in progress.');
    }
}
