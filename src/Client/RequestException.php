<?php

/*
 * This file is part of jiannei/laravel-http (MIT).
 * Adapted from Laravel v13.50.0 (c) Taylor Otwell. See LICENSE.
 */

namespace Jiannei\LaravelHttp\Client;

use GuzzleHttp\Psr7\Message;
use Psr\Http\Message\StreamInterface;

class RequestException extends HttpClientException
{
    /**
     * The response instance.
     *
     * @var Response
     */
    public $response;

    /** @var int|false|null */
    public $truncateExceptionsAt;

    /** @var int|false */
    public static $truncateAt = 120;

    /** @var bool */
    public $hasBeenSummarized = false;

    /**
     * @param  int|false|null  $truncateExceptionsAt
     */
    public function __construct(Response $response, $truncateExceptionsAt = null)
    {
        $this->response = $response;
        $this->truncateExceptionsAt = $truncateExceptionsAt;

        parent::__construct($this->prepareMessage($response), $response->status());
    }

    /** @return void */
    public static function truncate()
    {
        static::$truncateAt = 120;
    }

    /** @return void */
    public static function truncateAt(int $length)
    {
        static::$truncateAt = $length;
    }

    /** @return void */
    public static function dontTruncate()
    {
        static::$truncateAt = false;
    }

    /**
     * Refresh the summary once at reporting time and let the host log the exception.
     *
     * @return bool
     */
    public function report()
    {
        if (! $this->hasBeenSummarized) {
            $this->message = $this->prepareMessage($this->response);
            $this->hasBeenSummarized = true;
        }

        return false;
    }

    /** @return string */
    protected function prepareMessage(Response $response)
    {
        $message = "HTTP request returned status code {$response->status()}";
        $length = $this->truncateExceptionsAt ?? static::$truncateAt;
        $psrResponse = $response->toPsrResponse();
        $body = $psrResponse->getBody();

        if (! $body->isSeekable() || ! $body->isReadable()) {
            return $message;
        }

        $summary = is_int($length)
            ? $this->bodySummary($body, $length)
            : Message::toString($psrResponse);

        return $summary === null ? $message : $message.":\n{$summary}\n";
    }

    /**
     * Older PSR-7 summaries can split UTF-8 and miss truncation on streams of unknown size.
     *
     * @return string|null
     */
    private function bodySummary(StreamInterface $body, int $length)
    {
        $size = $body->getSize();
        if ($size === 0) {
            return null;
        }

        $position = $body->tell();

        try {
            $body->rewind();
            // Only an unknown size requires filling a short read to detect truncation.
            $summary = $size === null ? $this->readBytes($body, $length) : $body->read($length);
            $lookahead = $size === null && strlen($summary) === $length ? $body->read(1) : '';
            $truncated = $size > $length || $lookahead !== '';

            if ($truncated && preg_match('//u', $summary) !== 1) {
                $lookahead .= $this->readBytes($body, 3 - strlen($lookahead));
                $summary = $this->trimSplitCharacter($summary, $lookahead);
            }
        } finally {
            $body->seek($position);
        }

        if ($summary === null || preg_match('/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u', $summary) !== 0) {
            return null;
        }

        if ($truncated) {
            return $summary.' (truncated...)';
        }

        return $summary === '' ? null : $summary;
    }

    /** @return string */
    private function readBytes(StreamInterface $body, int $remaining)
    {
        $bytes = '';
        do {
            $chunk = $body->read($remaining);
            $bytes .= $chunk;
            $remaining -= strlen($chunk);
        } while ($remaining > 0 && $chunk !== '' && ! $body->eof());

        return $bytes;
    }

    /** @return string|null */
    private function trimSplitCharacter(string $summary, string $lookahead)
    {
        // Discard the last character only if up to three more bytes complete valid UTF-8.
        for ($i = 0; isset($lookahead[$i]); $i++) {
            $summary .= $lookahead[$i];
            if (preg_match('/.\z/us', $summary, $last, PREG_OFFSET_CAPTURE) === 1) {
                return substr($summary, 0, $last[0][1]);
            }
        }

        return null;
    }
}
