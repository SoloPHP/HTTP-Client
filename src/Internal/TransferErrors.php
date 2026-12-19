<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\NetworkException as GuzzleNetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException as GuzzleNetworkTimeoutException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException as GuzzleResponseTimeoutException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Solo\HttpClient\Exception\HttpClientException;
use Solo\HttpClient\Exception\NetworkException;
use Solo\HttpClient\Exception\NetworkTimeoutException;
use Solo\HttpClient\Exception\RequestException;
use Solo\HttpClient\Exception\ResponseTimeoutException;

/**
 * Sanitizes failures at the Guzzle boundary and maps them to the client's PSR-18 exceptions.
 *
 * @internal
 */
final class TransferErrors
{
    /** Also protects callers using getClient() directly, who expect Guzzle exception types. */
    public static function middleware(#[\SensitiveParameter] Redactor $redactor): callable
    {
        return static fn(callable $handler): callable => static function (
            #[\SensitiveParameter] RequestInterface $request,
            #[\SensitiveParameter] array $options
        ) use (
            $handler,
            $redactor
        ): PromiseInterface {
            try {
                $promise = Create::promiseFor($handler($request, $options));
            } catch (\Exception $e) {
                $promise = Create::rejectionFor($e);
            }

            return $promise->then(null, static fn(mixed $reason): PromiseInterface => Create::rejectionFor(
                $reason instanceof TransferException ? self::redact($reason, $redactor) : $reason
            ));
        };
    }

    /** Parsing fails before the request can reach the middleware. */
    public static function malformedUri(
        MalformedUriException $e,
        #[\SensitiveParameter] Redactor $redactor
    ): HttpClientException {
        return new HttpClientException(
            'HTTP request failed: ' . $redactor->message($e->getMessage()),
            0,
            self::redact($e, $redactor)
        );
    }

    public static function reject(
        #[\SensitiveParameter] mixed $reason,
        #[\SensitiveParameter] Redactor $redactor
    ): never {
        if (!$reason instanceof \Throwable) {
            throw new HttpClientException('HTTP request failed: ' . get_debug_type($reason));
        }
        if (!$reason instanceof GuzzleException) {
            throw $reason;
        }

        // The middleware may have been bypassed, or a custom exception may have resisted reconstruction.
        $message = 'HTTP request failed: ' . $redactor->message($reason->getMessage());
        $code = (int) $reason->getCode();

        throw match (true) {
            $reason instanceof ConnectTimeoutException, $reason instanceof GuzzleNetworkTimeoutException
                => new NetworkTimeoutException($reason->getRequest(), $message, $code, $reason),
            $reason instanceof GuzzleResponseTimeoutException
                => new ResponseTimeoutException($reason->getRequest(), $message, $code, $reason),
            $reason instanceof NetworkExceptionInterface
                => new NetworkException($reason->getRequest(), $message, $code, $reason),
            $reason instanceof RequestExceptionInterface
                => new RequestException($reason->getRequest(), $message, $code, $reason),
            default => new HttpClientException($message, $code, $reason),
        };
    }

    /**
     * Returns the exception unchanged when it holds nothing to hide, so its trace survives. Otherwise
     * returns a copy whose message and whole previous chain are redacted: Guzzle transfer exceptions keep
     * their class, request and response; other exceptions in the chain become RuntimeException naming the
     * original class. A Guzzle subclass with an unexpected constructor is returned unchanged.
     */
    private static function redact(
        #[\SensitiveParameter] \Throwable $e,
        #[\SensitiveParameter] Redactor $redactor
    ): \Throwable {
        $previous = $e->getPrevious() === null ? null : self::redact($e->getPrevious(), $redactor);
        $message = $redactor->message($e->getMessage());

        if ($message === $e->getMessage() && $previous === $e->getPrevious()) {
            return $e;
        }

        if ($e instanceof TransferException) {
            try {
                // The constructors of Guzzle's three transfer branches; ResponseException's is final.
                return match (true) {
                    $e instanceof ResponseException
                        => new ($e::class)($message, $e->getRequest(), $e->getResponse(), $previous),
                    $e instanceof GuzzleNetworkException => new ($e::class)($message, $e->getRequest(), $previous),
                    default => new ($e::class)($message, $e->getRequest(), (int) $e->getCode(), $previous),
                };
            } catch (\Throwable) {
                return $e;
            }
        }

        return new \RuntimeException($e::class . ': ' . $message, (int) $e->getCode(), $previous);
    }
}
