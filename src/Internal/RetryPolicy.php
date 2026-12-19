<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException as GuzzleNetworkException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RetryMiddleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Decides which requests can be retried and how long to wait between attempts.
 *
 * @internal
 */
final class RetryPolicy
{
    private const array IDEMPOTENT_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'];

    /** Guzzle omits the response from the delay callback when a handler rejects with an HTTP status. */
    private ?int $retryAfter = null;
    private ?int $bodyPosition = null;

    public function __construct(
        private readonly int $maxRetries,
        private readonly int $baseDelay,
        private readonly int $maxDelay,
        private readonly bool $retryNonIdempotent
    ) {
    }

    public function __invoke(callable $handler): callable
    {
        return function (
            #[\SensitiveParameter] RequestInterface $request,
            #[\SensitiveParameter] array $options
        ) use (
            $handler
        ): PromiseInterface {
            // The body cursor and Retry-After belong to one request, even during concurrent transfers.
            $policy = clone $this;
            $body = $request->getBody();
            $policy->bodyPosition = $body->isSeekable() ? $body->tell() : null;
            $retry = new RetryMiddleware($policy->prepareRetry(...), $handler, $policy->delay(...));

            return $retry($request, $options);
        };
    }

    private function prepareRetry(
        int $retries,
        #[\SensitiveParameter] RequestInterface $request,
        ?ResponseInterface $response,
        mixed $exception
    ): bool {
        if ($retries < 0 || $retries >= $this->maxRetries || $this->bodyPosition === null) {
            return false;
        }

        // A broken response transfer is a network error. Only a completed response supplies a status.
        if ($exception instanceof BadResponseException) {
            $response = $exception->getResponse();
        }
        if (!$this->isRetryable($request, $response?->getStatusCode(), $exception)) {
            return false;
        }

        // The handler or on_stats may have closed the body since we saved its position.
        $body = $request->getBody();
        if (!$body->isSeekable()) {
            return false;
        }
        if ($body->tell() !== $this->bodyPosition) {
            $body->seek($this->bodyPosition);
        }

        $this->retryAfter = $response === null
            ? null
            : RetryAfter::milliseconds($response->getHeaderLine('Retry-After'), time());
        return true;
    }

    private function isRetryable(
        #[\SensitiveParameter] RequestInterface $request,
        ?int $status,
        mixed $exception
    ): bool {
        $idempotent = $this->retryNonIdempotent
            || in_array(strtoupper($request->getMethod()), self::IDEMPOTENT_METHODS, true);

        return match (true) {
            $status !== null => $status === 429 || ($idempotent && $status >= 500),
            // Only a failed connection guarantees that even a POST or PATCH was never sent.
            $exception instanceof ConnectException => true,
            $exception instanceof GuzzleNetworkException,
            $exception instanceof ResponseTransferException => $idempotent,
            default => false,
        };
    }

    private function delay(int $retries): int
    {
        if ($this->retryAfter !== null) {
            return min($this->retryAfter, $this->maxDelay);
        }

        $delay = (int) min($this->maxDelay, $this->baseDelay * 2 ** min($retries - 1, 30));
        return $delay + min($this->maxDelay - $delay, random_int(0, intdiv($delay, 10)));
    }
}
