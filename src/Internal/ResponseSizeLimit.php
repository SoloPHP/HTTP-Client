<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\LazyOpenStream;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Solo\HttpClient\Exception\ResponseTooLargeException;

/**
 * The layer of withMaxResponseSize(), inside retries, so every attempt counts from zero. A response whose
 * Content-Length is over the limit is refused as soon as its headers arrive. Otherwise the body is counted as the
 * handler writes it to the sink, after decoding, so a compressed body cannot expand past the limit; a streamed
 * body is counted as it is read.
 *
 * @internal
 */
final readonly class ResponseSizeLimit
{
    /** Statuses whose Content-Length describes a body they do not carry */
    private const array BODILESS_STATUSES = [204, 304];

    public function __construct(private int $limit)
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('The response size limit must not be negative');
        }
    }

    public function limitWrites(
        #[\SensitiveParameter] RequestInterface $request,
        #[\SensitiveParameter] StreamInterface $sink
    ): StreamInterface {
        return new SizeLimitedStream($sink, $this->limit, false, $request);
    }

    public function __invoke(callable $handler): callable
    {
        $limit = $this->limit;
        return function (
            #[\SensitiveParameter] RequestInterface $request,
            #[\SensitiveParameter] array $options
        ) use (
            $handler,
            $limit
        ): PromiseInterface {
            $onHeaders = $options['on_headers'] ?? null;
            // An invalid on_headers is left for Guzzle to refuse.
            if ($onHeaders === null || is_callable($onHeaders)) {
                $options['on_headers'] = static function (
                    ResponseInterface $response,
                    mixed ...$rest
                ) use (
                    $request,
                    $limit,
                    $onHeaders
                ): void {
                    if (self::announcesMore($request, $response, $limit)) {
                        throw new ResponseTooLargeException($request, $limit);
                    }
                    if ($onHeaders !== null) {
                        $onHeaders($response, ...$rest);
                    }
                };
            }

            // Streaming is a hint. cURL still downloads into the sink, including when Guzzle
            // falls back to cURL with allow_url_fopen disabled. StreamHandler ignores this sink.
            $stream = ($options['stream'] ?? false) === true;
            $sink = self::sink($options['sink'] ?? null, $request);
            $limited = $this->limitWrites($request, $sink);
            $options['sink'] = $limited;

            return Create::promiseFor($handler($request, $options))->then(
                static function (mixed $response) use ($limited, $sink, $stream, $limit, $request): mixed {
                    if (!$response instanceof ResponseInterface) {
                        return $response;
                    }
                    $body = $response->getBody();
                    if ($body === $limited) {
                        // The download is complete. Release the counter and its request body.
                        return $response->withBody($sink);
                    }

                    return $stream
                        ? $response->withBody(new SizeLimitedStream($body, $limit, true, $request))
                        : $response;
                },
                // The handler reports the refusal wrapped in its own exception: the caller gets the refusal itself.
                static fn(mixed $reason): PromiseInterface => Create::rejectionFor(self::refusal($reason) ?? $reason)
            );
        };
    }

    /**
     * Whether the Content-Length of a response that carries a body is over the limit. Compared as digits, so a
     * length past PHP_INT_MAX cannot wrap around.
     */
    private static function announcesMore(RequestInterface $request, ResponseInterface $response, int $limit): bool
    {
        $status = $response->getStatusCode();
        $length = trim($response->getHeaderLine('Content-Length'));
        if (
            strtoupper($request->getMethod()) === 'HEAD'
            || $status < 200
            || in_array($status, self::BODILESS_STATUSES, true)
            || preg_match('/^\d+$/D', $length) !== 1
        ) {
            return false;
        }

        $length = ltrim($length, '0');
        $max = (string) $limit;

        return strlen($length) === strlen($max) ? strcmp($length, $max) > 0 : strlen($length) > strlen($max);
    }

    /** StreamHandler accepts wrapper URLs without a directory. Never pass an uncounted sink through. */
    private static function sink(
        #[\SensitiveParameter] mixed $sink,
        #[\SensitiveParameter] RequestInterface $request
    ): StreamInterface {
        return match (true) {
            $sink === null => new LazyOpenStream('php://temp', 'w+'),
            // A resource stays the caller's to close, as Guzzle leaves it.
            $sink instanceof StreamInterface, is_resource($sink) => BorrowedStream::wrap($sink),
            is_string($sink) && (
                preg_match('~^php://(?:output|memory|temp(?:/maxmemory:\d+)?)$~iD', $sink) === 1
                || is_dir(dirname($sink))
            ) => new LazyOpenStream($sink, 'w+'),
            default => throw new RequestException('Cannot open a size-limited response sink', $request),
        };
    }

    private static function refusal(mixed $reason): ?ResponseTooLargeException
    {
        while ($reason instanceof \Throwable) {
            if ($reason instanceof ResponseTooLargeException) {
                return $reason;
            }
            $reason = $reason->getPrevious();
        }

        return null;
    }
}
