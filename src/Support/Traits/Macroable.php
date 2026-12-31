<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Support\Traits;

use BadMethodCallException;
use Closure;
use ReflectionClass;
use ReflectionMethod;

/** @internal Laravel 5.x does not consistently support mixins or closure binding. */
trait Macroable
{
    /** @var array<string, callable> */
    protected static $macros = [];

    /**
     * @param  string  $name
     * @param  callable  $macro
     * @return void
     */
    public static function macro($name, $macro)
    {
        static::$macros[$name] = $macro;
    }

    /**
     * @param  object  $mixin
     * @param  bool  $replace
     * @return void
     */
    public static function mixin($mixin, $replace = true)
    {
        $methods = (new ReflectionClass($mixin))->getMethods(
            ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED
        );

        foreach ($methods as $method) {
            if ($replace || ! static::hasMacro($method->name)) {
                if (PHP_VERSION_ID < 80100) {
                    $method->setAccessible(true);
                }

                static::macro($method->name, $method->invoke($mixin));
            }
        }
    }

    /**
     * @param  string  $name
     * @return bool
     */
    public static function hasMacro($name)
    {
        return isset(static::$macros[$name]);
    }

    /** @return void */
    public static function flushMacros()
    {
        static::$macros = [];
    }

    /**
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     * @return mixed
     */
    public static function __callStatic($method, $parameters)
    {
        return self::invokeMacro($method, $parameters, null);
    }

    /**
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        return self::invokeMacro($method, $parameters, $this);
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     * @param  object|null  $instance
     * @return mixed
     */
    private static function invokeMacro(string $method, array $parameters, $instance)
    {
        if (! static::hasMacro($method)) {
            throw new BadMethodCallException(sprintf('Method %s::%s does not exist.', static::class, $method));
        }

        $macro = static::$macros[$method];
        if ($macro instanceof Closure) {
            // PHP 7 cannot inspect a closure's static flag. A static closure can
            // still use the class scope even though it cannot bind an instance.
            $macro = @$macro->bindTo($instance, static::class)
                ?? @$macro->bindTo(null, static::class)
                ?? $macro;
        }

        return $macro(...$parameters);
    }
}
