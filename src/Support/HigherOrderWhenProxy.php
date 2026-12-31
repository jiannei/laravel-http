<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Support;

/** @internal Older Illuminate releases do not support when()->condition()->action(). */
final class HigherOrderWhenProxy
{
    private $target;
    private $condition;
    private $negate;

    public function __construct($target, $negate, $condition)
    {
        $this->target = $target;
        $this->negate = $negate;
        $this->condition = $condition;
    }

    public function __get($key)
    {
        if ($this->condition === null) {
            $this->condition = (bool) $this->target->{$key} !== $this->negate;

            return $this;
        }

        return $this->condition ? $this->target->{$key} : $this->target;
    }

    public function __call($method, $parameters)
    {
        if ($this->condition === null) {
            $this->condition = (bool) $this->target->{$method}(...$parameters) !== $this->negate;

            return $this;
        }

        return $this->condition ? $this->target->{$method}(...$parameters) : $this->target;
    }
}
