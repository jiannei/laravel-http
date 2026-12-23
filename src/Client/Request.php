<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v7.30.7 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use ArrayAccess;
use LogicException;
use Psr\Http\Message\RequestInterface;

/** @implements ArrayAccess<array-key, mixed> */
class Request implements ArrayAccess
{
    /**
     * The underlying PSR request.
     *
     * @var RequestInterface
     */
    protected $request;

    /**
     * The decoded payload for the request.
     *
     * @var array<mixed>|null
     */
    protected $data;

    /**
     * Create a new request instance.
     *
     * @param  RequestInterface  $request
     * @return void
     */
    public function __construct($request)
    {
        $this->request = $request;
    }

    /**
     * Get the request method.
     *
     * @return string
     */
    public function method()
    {
        return $this->request->getMethod();
    }

    /**
     * Get the URL of the request.
     *
     * @return string
     */
    public function url()
    {
        return (string) $this->request->getUri();
    }

    /**
     * Determine if the request has a given header.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return bool
     */
    public function hasHeader($key, $value = null)
    {
        if (! $this->request->hasHeader($key)) {
            return false;
        }

        return $value === null || empty(array_diff((array) $value, $this->header($key)));
    }

    /**
     * Determine if the request has the given headers.
     *
     * @param  array<string, mixed>|string  $headers
     * @return bool
     */
    public function hasHeaders($headers)
    {
        if (is_string($headers)) {
            return $this->hasHeader($headers);
        }

        foreach ($headers as $key => $value) {
            if (! $this->hasHeader($key, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the values for the header with the given name.
     *
     * @param  string  $key
     * @return string[]
     */
    public function header($key)
    {
        return $this->request->getHeader($key);
    }

    /**
     * Get the request headers.
     *
     * @return array<string, string[]>
     */
    public function headers()
    {
        return $this->request->getHeaders();
    }

    /**
     * Get the body of the request.
     *
     * @return string
     */
    public function body()
    {
        return (string) $this->request->getBody();
    }

    /**
     * Determine if the request contains the given file.
     *
     * @param  string  $name
     * @param  string|resource|null  $value
     * @param  string|null  $filename
     * @return bool
     */
    public function hasFile($name, $value = null, $filename = null)
    {
        if (! $this->isMultipart()) {
            return false;
        }

        foreach ($this->data ?? [] as $file) {
            if (! is_array($file) || ! isset($file['name'], $file['contents'])) {
                continue;
            }

            if ($file['name'] === $name &&
                ($value === null || $file['contents'] === $value) &&
                ($filename === null || ($file['filename'] ?? null) === $filename)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the request's data (form parameters or JSON).
     *
     * @return array<mixed>
     */
    public function data()
    {
        if ($this->isForm()) {
            return $this->parameters();
        } elseif ($this->isJson()) {
            return $this->json();
        }

        return $this->data ?? [];
    }

    /**
     * Get the request's form parameters.
     *
     * @return array<mixed>
     */
    protected function parameters()
    {
        if ($this->data === null) {
            parse_str($this->body(), $parameters);

            $this->data = $parameters;
        }

        return $this->data;
    }

    /**
     * Get the JSON decoded body of the request.
     *
     * @return array<mixed>
     */
    protected function json()
    {
        if ($this->data === null) {
            $decoded = json_decode($this->body(), true);
            $this->data = is_array($decoded) ? $decoded : [];
        }

        return $this->data;
    }

    /**
     * Determine if the request is simple form data.
     *
     * @return bool
     */
    public function isForm()
    {
        return $this->hasHeader('Content-Type', 'application/x-www-form-urlencoded');
    }

    /**
     * Determine if the request is JSON.
     *
     * @return bool
     */
    public function isJson()
    {
        return strpos($this->header('Content-Type')[0] ?? '', 'json') !== false;
    }

    /**
     * Determine if the request is multipart.
     *
     * @return bool
     */
    public function isMultipart()
    {
        return strpos($this->header('Content-Type')[0] ?? '', 'multipart') !== false;
    }

    /**
     * Set the decoded data on the request.
     *
     * @param  array<mixed>  $data
     * @return $this
     */
    public function withData(array $data)
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Get the underlying PSR compliant request instance.
     *
     * @return RequestInterface
     */
    public function toPsrRequest()
    {
        return $this->request;
    }

    /**
     * Determine if the given offset exists.
     *
     * @param  array-key  $offset
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function offsetExists($offset)
    {
        return isset($this->data()[$offset]);
    }

    /**
     * Get the value for a given offset.
     *
     * @param  array-key  $offset
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->data()[$offset];
    }

    /**
     * Set the value at the given offset.
     *
     * @param  array-key|null  $offset
     * @param  mixed  $value
     * @return void
     *
     * @throws LogicException
     */
    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $value)
    {
        throw new LogicException('Request data may not be mutated using array access.');
    }

    /**
     * Unset the value at the given offset.
     *
     * @param  array-key  $offset
     * @return void
     *
     * @throws LogicException
     */
    #[\ReturnTypeWillChange]
    public function offsetUnset($offset)
    {
        throw new LogicException('Request data may not be mutated using array access.');
    }
}
