<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client\Concerns;

use Composer\InstalledVersions;
use GuzzleHttp\Psr7\CachingStream;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\UriTemplate\UriTemplate;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Stringable;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/** @internal */
trait PreparesRequestOptions
{
    /** @var array<string, mixed> */
    protected $options = [
        'connect_timeout' => 10,
        'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        'http_errors' => false,
        'timeout' => 30,
    ];

    /** @var string[] */
    protected $mergeableOptions = ['cookies', 'form_params', 'headers', 'json', 'multipart', 'query'];

    /** @return array<string, mixed> */
    public function getOptions()
    {
        return $this->options;
    }

    /** @return $this */
    public function withOptions(array $options)
    {
        $defaults = $this->withoutStaleCredentials($this->options, $options);
        $mergeable = array_intersect_key($options, array_flip($this->mergeableOptions));
        $this->options = array_replace_recursive(array_merge_recursive($defaults, $mergeable), $options);

        return $this;
    }

    /**
     * Unlike withOptions(), arguments passed to a verb replace list entries by index.
     *
     * @param  array<string, mixed>  ...$options
     * @return array<string, mixed>
     */
    public function mergeOptions(...$options)
    {
        $merged = $this->options;
        foreach ($options as $set) {
            $merged = array_replace_recursive($this->withoutStaleCredentials($merged, $set), $set);
        }

        return $merged;
    }

    private function withoutStaleCredentials(array $defaults, array $options): array
    {
        // Guzzle applies auth after headers. An old auth scheme must not override a new one.
        $auth = array_key_exists('auth', $options);
        $token = is_array($options['headers'] ?? null)
            && array_key_exists('authorization', array_change_key_case($options['headers']));
        if ($auth || $token) {
            unset($defaults['auth']);
            if (($token || is_array($options['auth'])) && isset($defaults['headers'])) {
                $defaults['headers'] = array_diff_ukey($defaults['headers'], ['Authorization' => null], 'strcasecmp');
            }
        }

        return $defaults;
    }

    protected function expandUrlParameters(string $url)
    {
        if (! $this->urlParameters || strpos($url, '{') === false) {
            return $url;
        }

        // A missing path delimiter in e.g. https://api.test{/id} can change the host.
        if (! class_exists(InstalledVersions::class)
            || ! InstalledVersions::isInstalled('guzzlehttp/uri-template')
            || strpos((string) InstalledVersions::getVersion('guzzlehttp/uri-template'), '2.') !== 0
            || ! class_exists(UriTemplate::class)) {
            throw new LogicException('Install guzzlehttp/uri-template ^2.0 with Composer 2 to expand URL parameters.');
        }

        return UriTemplate::expand($url, $this->urlParameters);
    }

    /** Consume body and files once, before scheduling any retry or asynchronous transfer. */
    protected function parseHttpOptions(array $options)
    {
        foreach ($options as $key => $value) {
            if ($key === $this->bodyFormat && is_array($value) && in_array($key, ['json', 'form_params'], true)) {
                // Laravel's payload merge reindexes numeric keys only at the top level.
                $options[$key] = array_merge($value);
            } elseif ($value instanceof Arrayable && ! ($key === 'json' && $value instanceof JsonSerializable)) {
                $options[$key] = $value->toArray();
            }
        }

        if ($this->bodyFormat === 'body' && ($this->pendingBody !== null || is_array($options['body'] ?? null))) {
            $options['body'] = $this->pendingBody;
        } elseif ($this->bodyFormat === 'multipart' && isset($options['multipart'])) {
            $options['multipart'] = array_merge(
                $this->parseMultipartBodyFormat($options['multipart']), $this->pendingFiles
            );
        } elseif (! isset($options[$this->bodyFormat])) {
            // A verb with no payload must not send a default JSON body on GET or DELETE.
            $options[$this->bodyFormat] = $this->pendingBody;
        }

        $this->pendingBody = null;
        $this->pendingFiles = [];

        return $options;
    }

    protected function parseMultipartBodyFormat(array $data)
    {
        $parts = [];
        foreach ($data as $key => $value) {
            $parts[] = is_array($value) && isset($value['name'], $value['contents'])
                ? $value : ['name' => $key, 'contents' => $value];
        }

        return $parts;
    }

    /**
     * Keep the same logical start for retries and for transport-level rewinds.
     *
     * @return array<int, array{StreamInterface, int}>
     */
    private function prepareStreams(array &$options): array
    {
        $streams = [];
        $wrap = function ($contents) use (&$streams) {
            if (! is_resource($contents) && ! $contents instanceof StreamInterface) {
                return $contents;
            }

            $stream = $this->replayableStream(Utils::streamFor($contents));
            $streams[] = [$stream, 0];

            return $stream;
        };

        if (isset($options['body'])) {
            $options['body'] = $wrap($options['body']);
        }
        foreach ($options['multipart'] ?? [] as $index => $part) {
            if (isset($part['contents'])) {
                $options['multipart'][$index]['contents'] = $wrap($part['contents']);
            }
        }

        return $streams;
    }

    private function replayableStream(StreamInterface $source): StreamInterface
    {
        $stream = $source;
        $canRewind = $knownSize = false;
        try {
            $offset = $source->tell();
            if (is_int($offset) && $offset >= 0) {
                // LimitStream checks the cursor again. Only cache the remaining interval.
                $stream = $offset === 0 ? $source : new LimitStream($source, -1, $offset);
                $canRewind = $stream->isSeekable();
                $size = $source->getSize();
                // Pipes can report a stat size of zero despite having unread bytes.
                $knownSize = is_int($size) && $size >= $offset && ($size > 0 || $canRewind);
            }
        } catch (Throwable $e) {
            // If only the size probe failed we can still rewind to the known start.
        }

        if (! $knownSize) {
            $stream = FnStream::decorate($stream, [
                'getSize' => static function () {
                    return null;
                },
                // FnStream calls close() on destruction; the caller owns the source.
                'close' => static function () {},
            ]);
        }

        return $canRewind ? $stream : new CachingStream($stream);
    }

    /** @return array<mixed> */
    protected function parseRequestData($method, $url, array $options, array $input)
    {
        // Raw bodies can still be replaced by middleware. Let Request decode the outgoing bytes lazily.
        if (isset($options['body'])) {
            return [];
        }

        foreach ([$this->bodyFormat, 'json', 'form_params', 'multipart'] as $format) {
            if (isset($options[$format])) {
                // Laravel exposes non-empty verb input to assertions, not the merged wire payload.
                $data = $format === 'multipart' ? $options[$format] : $this->normalizeValue($input[$format] ?? [], false);
                if ($data instanceof JsonSerializable) {
                    $data = $data->jsonSerialize();
                }

                return is_array($data) ? $data : [];
            }
        }

        $query = $input['query'] ?? null;
        if ($query === null && in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            $query = parse_url($url, PHP_URL_QUERY);
        }
        if (is_string($query)) {
            parse_str($query, $data);

            return $data;
        }

        return is_array($query) ? $query : [];
    }

    protected function normalizeRequestOptions(array $options)
    {
        foreach ($options as $key => $value) {
            if ($key === 'headers' && is_array($value)) {
                $options[$key] = $this->normalizeHeaders($value);
            } elseif ($key === 'multipart' && is_array($value)) {
                foreach ($value as $index => $part) {
                    if (isset($part['headers'])) {
                        $part['headers'] = $this->normalizeHeaders($part['headers'], true);
                    }
                    $options[$key][$index] = $this->normalizeValue($part, true);
                }
            } elseif ($key === 'body') {
                $options[$key] = $this->normalizeBody($value);
            } else {
                $options[$key] = $this->normalizeValue($value, $key === 'query' || $key === 'form_params');
            }
        }

        return $options;
    }

    private function normalizeBody($body)
    {
        if ($body instanceof Stringable) {
            $body = (string) $body;
        }
        if ($body !== null && ! is_string($body) && ! is_resource($body) && ! $body instanceof StreamInterface) {
            throw new InvalidArgumentException('HTTP request body must be a string, resource, Psr\\Http\\Message\\StreamInterface, or null.');
        }

        return $body;
    }

    private function normalizeHeaders(array $headers, $multipart = false): array
    {
        foreach ($headers as $name => $value) {
            if ($value === []) {
                $headers[$name] = '';
                continue;
            }

            $items = ! $multipart && is_array($value) ? $value : [$value];
            foreach ($items as $key => $item) {
                if ($item !== null && ! is_scalar($item) && ! $item instanceof Stringable) {
                    throw new InvalidArgumentException($multipart
                        ? 'Multipart header values must be scalar, null, or Laravel Stringable.'
                        : 'HTTP header values must be scalar, null, Laravel Stringable, or arrays of scalar, null, or Laravel Stringable values.');
                }
                $items[$key] = (string) $this->normalizeValue($item, true);
            }
            $headers[$name] = is_array($value) ? $items : $items[0];
        }

        return $headers;
    }

    private function normalizeValue($value, $stringifyFloats)
    {
        if ($value instanceof Stringable) {
            return (string) $value;
        }
        if ($stringifyFloats && is_float($value) && ! is_finite($value)) {
            return is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF');
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->normalizeValue($item, $stringifyFloats);
            }
        }

        return $value;
    }
}
