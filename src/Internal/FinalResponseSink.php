<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\LazyOpenStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Solo\HttpClient\Exception\ResponseTooLargeException;

/**
 * Rewinding a caller's sink leaves the tail of a longer, discarded response in place.
 * Let Guzzle allocate its own temporary body per attempt and copy only the final one.
 *
 * @internal
 */
final readonly class FinalResponseSink
{
    public function __construct(private bool $mayRetry, private ?ResponseSizeLimit $sizeLimit)
    {
    }

    public function __invoke(callable $handler): callable
    {
        return function (
            #[\SensitiveParameter] RequestInterface $request,
            #[\SensitiveParameter] array $options
        ) use (
            $handler
        ) {
            $sink = $options['sink'] ?? null;
            $canRepeat = $this->mayRetry || !empty($options['allow_redirects']);
            if ($sink === null || !$canRepeat) {
                return $handler($request, $options);
            }
            $stream = !empty($options['stream']);

            // Opening php://output again would append to the same irreversible output stream.
            if (is_string($sink) && strcasecmp($sink, 'php://output') === 0) {
                $sink = new LazyOpenStream($sink, 'w+');
            } elseif (is_string($sink)) {
                $onHeaders = $options['on_headers'] ?? null;
                if (!$stream && $request->getMethod() !== 'HEAD' && ($onHeaders === null || is_callable($onHeaders))) {
                    $options['on_headers'] = self::fileHeaders($sink, $onHeaders);
                }
                return $handler($request, $options);
            }
            if (!is_resource($sink) && !$sink instanceof StreamInterface) {
                return $handler($request, $options);
            }
            $target = BorrowedStream::wrap($sink);
            unset($options['sink']);

            // StreamHandler ignores a sink, even for a seekable empty response. Copy only a body
            // returned from one of our buffers, without retaining discarded attempts.
            $buffers = $stream ? new \WeakMap() : null;
            if ($buffers !== null) {
                $options[self::class] = $buffers;
            }

            return Create::promiseFor($handler($request, $options))->then(
                fn(mixed $response): mixed => $response instanceof ResponseInterface
                    ? $this->copy($request, $response, $target, $buffers)
                    : $response,
                function (#[\SensitiveParameter] mixed $reason) use ($target, $buffers): PromiseInterface {
                    // With http_errors, the last response can arrive as a rejected promise.
                    if ($reason instanceof BadResponseException) {
                        $response = $this->copy($reason->getRequest(), $reason->getResponse(), $target, $buffers);
                        $reason = $reason->withResponse($response);
                    }
                    return Create::rejectionFor($reason);
                }
            );
        };
    }

    /** Inside redirects and retries, before the size limit wraps the sink. */
    public static function bufferAttempt(callable $handler): callable
    {
        return static function (
            #[\SensitiveParameter] RequestInterface $request,
            #[\SensitiveParameter] array $options
        ) use (
            $handler
        ) {
            $buffers = $options[self::class] ?? null;
            if ($buffers instanceof \WeakMap) {
                unset($options[self::class]);
                $buffer = new LazyOpenStream('php://temp', 'w+');
                $buffers[$buffer] = true;
                $options['sink'] = $buffer;
            }

            return $handler($request, $options);
        };
    }

    /**
     * File paths are opened afresh on each attempt, so large downloads can go straight to disk.
     * StreamHandler skips opening a path on 204/304. Clear a previous attempt's data only
     * after another response in this request, leaving a standalone 304 alone.
     */
    private static function fileHeaders(#[\SensitiveParameter] string $path, ?callable $onHeaders): callable
    {
        $received = false;
        return static function (
            ResponseInterface $response,
            mixed ...$rest
        ) use (
            $path,
            $onHeaders,
            &$received
        ): void {
            if ($onHeaders !== null) {
                $onHeaders($response, ...$rest);
            }
            if ($received && in_array($response->getStatusCode(), [204, 304], true) && is_file($path)) {
                fclose(Utils::tryFopen($path, 'w+'));
            }
            $received = true;
        };
    }

    /** @param \WeakMap<object, mixed>|null $buffers */
    private function copy(
        #[\SensitiveParameter] RequestInterface $request,
        #[\SensitiveParameter] ResponseInterface $response,
        #[\SensitiveParameter] StreamInterface $target,
        ?\WeakMap $buffers
    ): ResponseInterface {
        try {
            $body = $response->getBody();
            if ($buffers !== null && !isset($buffers[$body])) {
                return $response;
            }
            if ($body->isSeekable()) {
                $body->rewind();
            }
            // A custom handler or middleware can replace the body after the per-attempt size check.
            Utils::copyToStream($body, $this->sizeLimit?->limitWrites($request, $target) ?? $target);
            if ($target->isSeekable()) {
                $target->rewind();
            }
        } catch (ResponseTooLargeException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new ResponseException('Failed to write the response to the sink', $request, $response, $e);
        }

        return $response->withBody($target);
    }
}
