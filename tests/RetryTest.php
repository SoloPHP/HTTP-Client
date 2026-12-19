<?php

declare(strict_types=1);

namespace Solo\HttpClient\Tests;

use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;
use Solo\HttpClient\Exception\NetworkException;
use Solo\HttpClient\Exception\RequestException;
use Solo\HttpClient\HttpClient;
use Solo\HttpClient\Internal\RetryAfter;

/**
 * Issues #2 (POST retried by default), #3 (unbounded Retry-After), #13 (unbounded backoff);
 * review: consumed non-seekable bodies were retried empty.
 */
final class RetryTest extends TestCase
{
    public function testRetriesAreDisabledByDefault(): void
    {
        $client = $this->client([new Response(500), new Response(500), self::ok()]);

        self::assertSame(500, $client->post('/charge', ['json' => ['amount' => 100]])->status());
        self::assertSame(500, $client->get('/users')->status());
        self::assertCount(2, $this->sent);
    }

    public function testPostIsNotRetriedOn5xx(): void
    {
        $response = $this->client([new Response(500), self::ok()])->retry(3)->post('/charge');

        self::assertSame(500, $response->status());
        self::assertCount(1, $this->sent);
    }

    public function testPostIsNotRetriedAfterTimeoutBecauseServerMayHaveProcessedIt(): void
    {
        $client = $this->client([self::timeoutError(), self::ok()])->retry(3);

        try {
            $client->post('/charge');
            self::fail('Expected exception');
        } catch (NetworkException) {
            self::assertCount(1, $this->sent);
        }
    }

    public function testPostIsRetriedWhenRequestWasNotSent(): void
    {
        $response = $this->client([self::connectError(), self::ok()])->retry(3)->post('/charge');

        self::assertSame(200, $response->status());
        self::assertCount(2, $this->sent);
    }

    public function testPostIsRetriedOn429(): void
    {
        $response = $this->client([new Response(429), self::ok()])->retry(3, 1)->post('/charge');

        self::assertSame(200, $response->status());
        self::assertCount(2, $this->sent);
    }

    public function testPostIsRetriedOn5xxWhenExplicitlyAllowed(): void
    {
        $response = $this->client([new Response(500), self::ok()])
            ->retry(3, 1, retryNonIdempotent: true)
            ->post('/charge', ['headers' => ['Idempotency-Key' => 'abc']]);

        self::assertSame(200, $response->status());
        self::assertCount(2, $this->sent);
    }

    public function testIdempotentRequestIsRetriedOn5xxAndNetworkErrors(): void
    {
        $response = $this->client([new Response(503), self::timeoutError(), self::ok()])->retry(3, 1)->get('/users');

        self::assertSame(200, $response->status());
        self::assertCount(3, $this->sent);
    }

    public function testMaxRetriesIsRespected(): void
    {
        $client = $this->client([new Response(500), new Response(500), new Response(500), self::ok()]);

        self::assertSame(500, $client->retry(2, 1)->get('/users')->status());
        self::assertCount(3, $this->sent);
    }

    public function testHugeRetryAfterIsCappedByMaxDelay(): void
    {
        self::assertSame(30000, $this->delayAfter('99999999'));
        self::assertSame(500, $this->delayAfter('99999999', maxDelayMs: 500));
        self::assertSame(500, $this->delayAfter(str_repeat('9', 30), maxDelayMs: 500));
    }

    public function testInvalidRetryAfterFallsBackToBackoff(): void
    {
        foreach (['-1', 'garbage', '1.5'] as $value) {
            $delay = $this->delayAfter($value, delayMs: 100);
            self::assertIsInt($delay);
            self::assertGreaterThanOrEqual(100, $delay, "Retry-After: {$value}");
            self::assertLessThanOrEqual(110, $delay, "Retry-After: {$value}");
        }
    }

    public function testInvalidCalendarDateFallsBackToBackoff(): void
    {
        self::assertSame(100, $this->delayAfter('Fri, 31 Feb 2023 10:00:00 GMT', 100, 100));
    }

    public function testRetryAfterIsHonoredWhenTheHandlerRejectsWithAnHttpStatus(): void
    {
        $failure = static fn(RequestInterface $r) => new ServerException(
            'Try later',
            $r,
            new Response(503, ['Retry-After' => '2'])
        );
        $this->client([$failure, self::timeoutError(), self::ok()])->retry(2, 0)->get('/');

        self::assertSame(2000, $this->sent[1]['options']['delay']);
        self::assertSame(0, $this->sent[2]['options']['delay'], 'A network failure must not reuse Retry-After');
    }

    public function testHttpDateRetryAfterIsSupported(): void
    {
        $delay = $this->delayAfter(gmdate('D, d M Y H:i:s \G\M\T', time() + 20));
        self::assertIsInt($delay);
        self::assertGreaterThanOrEqual(18000, $delay);
        self::assertLessThanOrEqual(20000, $delay);

        self::assertSame(0, $this->delayAfter(gmdate('D, d M Y H:i:s \G\M\T', time() - 3600)));
    }

    public function testObsoleteHttpDatesInRetryAfter(): void
    {
        self::assertSame(0, $this->delayAfter('Sunday, 06-Nov-94 08:49:37 GMT'));
        self::assertSame(0, $this->delayAfter('Sun Nov  6 08:49:37 1994'));
        self::assertSame(0, $this->delayAfter('Sun Nov 13 08:49:37 1994'));
        $future = time() + 3600;
        self::assertSame(30000, $this->delayAfter(gmdate('l, d-M-y H:i:s \G\M\T', $future)));
        $asctime = gmdate('D M ', $future) . sprintf('%2d', gmdate('j', $future)) . gmdate(' H:i:s Y', $future);
        self::assertSame(30000, $this->delayAfter($asctime));
    }

    public function testMalformedObsoleteDatesUseBackoff(): void
    {
        foreach (['Monday, 06-Nov-94 08:49:37 GMT', 'Sun Nov 6 08:49:37 1994', 'Sun Feb 30 08:49:37 1994'] as $date) {
            self::assertSame(100, $this->delayAfter($date, 100, 100));
        }
    }

    public function testRfc850CenturyChangesOnlyBeyondFiftyYears(): void
    {
        $now = gmmktime(12, 0, 0, 1, 1, 2026);
        $limit = gmmktime(12, 0, 0, 1, 1, 2076);
        $past = gmmktime(12, 0, 1, 1, 1, 1976);
        $format = 'l, d-M-y H:i:s \G\M\T';

        self::assertSame(($limit - $now) * 1000, RetryAfter::milliseconds(gmdate($format, $limit), $now));
        self::assertSame(0, RetryAfter::milliseconds(gmdate($format, $past), $now));
    }

    public function testBackoffIsExponentialAndCapped(): void
    {
        $queue = array_merge(array_fill(0, 5, new Response(500)), [self::ok()]);
        $this->client($queue)->retry(5, 100, 300)->get('/');

        $delays = array_map(static fn(array $sent): mixed => $sent['options']['delay'], array_slice($this->sent, 1));
        self::assertCount(5, $delays);
        self::assertGreaterThanOrEqual(100, $delays[0]);
        self::assertLessThanOrEqual(110, $delays[0]);
        self::assertGreaterThanOrEqual(200, $delays[1]);
        self::assertLessThanOrEqual(220, $delays[1]);
        self::assertSame([300, 300, 300], array_slice($delays, 2));
    }

    public function testNonSeekableBodyIsNotRetried(): void
    {
        $bodies = [];
        $client = $this->consumingClient([new Response(503), self::ok()], $bodies)->retry(3, 1);

        $response = $client->put('/x', ['body' => new NoSeekStream(Utils::streamFor('PAYLOAD'))]);

        self::assertSame(503, $response->status());
        self::assertSame(['PAYLOAD'], $bodies);
    }

    public function testSeekableBodyIsRetriedIntact(): void
    {
        $bodies = [];
        $client = $this->consumingClient([new Response(503), self::ok()], $bodies)->retry(3, 1);

        $response = $client->put('/x', ['body' => 'PAYLOAD']);

        self::assertSame(200, $response->status());
        self::assertSame(['PAYLOAD', 'PAYLOAD'], $bodies);
    }

    public function testUploadClosedAfterTheFirstAttemptIsNotRetried(): void
    {
        $client = $this->client([new Response(503), self::ok()])->retry(1, 0);
        $response = $client->put('/upload', [
            'body' => 'PAYLOAD',
            'on_stats' => static function (TransferStats $stats): void {
                $stats->getRequest()->getBody()->close();
            },
        ]);

        self::assertSame(503, $response->status());
        self::assertCount(1, $this->sent);
    }

    public function testRetryRestoresTheOriginalPositionForHandlersThatReadFromTheCursor(): void
    {
        $bodies = [];
        $client = $this->consumingClient([new Response(503), self::ok()], $bodies)->retry(1, 0);
        $body = Utils::streamFor('prefix-PAYLOAD');
        $body->seek(7);

        $client->put('/x', ['body' => $body]);

        self::assertSame(['PAYLOAD', 'PAYLOAD'], $bodies);
    }

    public function testPostIsRetriedAfterConnectTimeoutBecauseNothingWasSent(): void
    {
        $failure = static fn(RequestInterface $r) => new ConnectTimeoutException('Connect timed out', $r);
        $response = $this->client([$failure, self::ok()])->retry(3)->post('/charge');

        self::assertSame(200, $response->status());
        self::assertCount(2, $this->sent);
    }

    /**
     * A transfer that breaks after the response headers is a network error, not a 200 response.
     */
    public function testBrokenResponseTransferIsRetriedForGetOnly(): void
    {
        $failure = static fn(RequestInterface $r) => new ResponseTimeoutException('Body timed out', $r, new Response());

        self::assertSame(200, $this->client([$failure, self::ok()])->retry(3)->get('/users')->status());
        self::assertCount(2, $this->sent);

        $this->sent = [];
        try {
            $this->client([$failure, self::ok()])->retry(3)->post('/charge');
            self::fail('Expected exception');
        } catch (RequestException) {
            self::assertCount(1, $this->sent);
        }
    }

    /**
     * A transfer that a callback or the sink stopped would stop again, and so would a request that Guzzle refuses.
     */
    public function testFailureThatIsNotANetworkErrorIsNotRetried(): void
    {
        $failures = [
            'callback abort' => static fn(RequestInterface $r) => new ResponseException(
                'The transfer was aborted by the progress callback',
                $r,
                new Response()
            ),
            'refused request' => static fn(RequestInterface $r) => new GuzzleRequestException('Unsupported scheme', $r),
        ];

        foreach ($failures as $name => $failure) {
            $this->sent = [];
            try {
                $this->client([$failure, self::ok()])->retry(3)->get('/users');
                self::fail("Expected exception: {$name}");
            } catch (RequestException) {
                self::assertCount(1, $this->sent, $name);
            }
        }
    }

    public function testNegativeParametersAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client([])->retry(-1);
    }

    /**
     * Delay chosen for the single retry after a 503 with the given Retry-After header.
     */
    private function delayAfter(string $retryAfter, int $delayMs = 1000, int $maxDelayMs = 30000): mixed
    {
        $this->sent = [];
        $this->client([new Response(503, ['Retry-After' => $retryAfter]), self::ok()])
            ->retry(1, $delayMs, $maxDelayMs)
            ->get('/');

        return $this->sent[1]['options']['delay'];
    }

    /**
     * Consume the body from its current position, without rewinding it on behalf of the client.
     *
     * @param list<mixed> $queue
     * @param list<string> $bodies
     */
    private function consumingClient(array $queue, array &$bodies): HttpClient
    {
        $recording = $this->recordingHandler($queue);

        return new HttpClient('https://api.test', [
            'handler' => static function (RequestInterface $request, array $options) use ($recording, &$bodies) {
                $bodies[] = $request->getBody()->getContents();
                return $recording($request, $options);
            },
        ]);
    }
}
