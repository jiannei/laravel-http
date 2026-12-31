<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use RuntimeException;

class StrayRequestException extends RuntimeException
{
    public function __construct(string $uri)
    {
        parent::__construct('Attempted request to ['.$uri.'] without a matching fake.');
    }
}
