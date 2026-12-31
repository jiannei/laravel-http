<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client\Concerns;

trait DeterminesStatusCode
{
    /** @return bool */
    public function ok()
    {
        return $this->status() === 200;
    }

    /** @return bool */
    public function created()
    {
        return $this->status() === 201;
    }

    /** @return bool */
    public function accepted()
    {
        return $this->status() === 202;
    }

    /**
     * @param  int  $status
     * @return bool
     */
    public function noContent($status = 204)
    {
        return $this->status() === $status && $this->body() === '';
    }

    /** @return bool */
    public function movedPermanently()
    {
        return $this->status() === 301;
    }

    /** @return bool */
    public function found()
    {
        return $this->status() === 302;
    }

    /** @return bool */
    public function notModified()
    {
        return $this->status() === 304;
    }

    /** @return bool */
    public function badRequest()
    {
        return $this->status() === 400;
    }

    /** @return bool */
    public function unauthorized()
    {
        return $this->status() === 401;
    }

    /** @return bool */
    public function paymentRequired()
    {
        return $this->status() === 402;
    }

    /** @return bool */
    public function forbidden()
    {
        return $this->status() === 403;
    }

    /** @return bool */
    public function notFound()
    {
        return $this->status() === 404;
    }

    /** @return bool */
    public function requestTimeout()
    {
        return $this->status() === 408;
    }

    /** @return bool */
    public function conflict()
    {
        return $this->status() === 409;
    }

    /** @return bool */
    public function unprocessableContent()
    {
        return $this->status() === 422;
    }

    /** @return bool */
    public function unprocessableEntity()
    {
        return $this->unprocessableContent();
    }

    /** @return bool */
    public function tooManyRequests()
    {
        return $this->status() === 429;
    }
}
