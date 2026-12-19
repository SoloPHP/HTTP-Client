<?php

declare(strict_types=1);

namespace Solo\HttpClient\Tests;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Solo\HttpClient\Exception\RequestException;
use Solo\HttpClient\Exception\ResponseTooLargeException;
use Solo\HttpClient\HttpClient;

/** Exercise the real transport, including its rewind of a seekable response body. */
final class SinkIntegrationTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    /** @return iterable<string, array{string, bool, bool}> */
    public static function attempts(): iterable
    {
        foreach (['retry', 'redirect', 'partial'] as $step) {
            foreach ([false, true] as $psr) {
                foreach ([false, true] as $limit) {
                    $name = $step . ($psr ? ' PSR-7' : ' resource') . ($limit ? ' limited' : '');
                    yield $name => [$step, $psr, $limit];
                }
            }
        }
    }

    #[DataProvider('attempts')]
    public function testOnlyTheFinalBodyReachesTheSink(string $step, bool $psr, bool $limit): void
    {
        $client = $this->serve([$step, 'ok']);
        if ($step !== 'redirect') {
            $client = $client->retry(1, 0);
        }
        if ($limit) {
            $client = $client->withMaxResponseSize(100);
        }
        $sink = $psr ? Utils::streamFor() : Utils::tryFopen('php://temp', 'w+');
        $response = $client->get('/', ['sink' => $sink]);

        self::assertSame(200, $response->status());
        self::assertSame('ok', $response->body());
        if ($psr) {
            self::assertSame($sink, $response->toPsrResponse()->getBody());
            self::assertSame('ok', (string) $sink);
        } else {
            $response->toPsrResponse()->getBody()->close();
            self::assertIsResource($sink);
            rewind($sink);
            self::assertSame('ok', stream_get_contents($sink));
            fclose($sink);
        }
    }

    public function testAsyncRedirectAndRetryDoNotWriteToANonSeekableSinkBeforeTheFinalResponse(): void
    {
        $written = '';
        $sink = FnStream::decorate(Utils::streamFor(), [
            'isSeekable' => static fn(): bool => false,
            'write' => static function (string $chunk) use (&$written): int {
                $written .= $chunk;
                return strlen($chunk);
            },
        ]);
        $client = $this->serve(['redirect', 'retry', 'ok'])->retry(1, 0);
        $response = $client->getAsync('/', ['sink' => $sink])->wait();

        self::assertSame(200, $response->status());
        self::assertSame('ok', $written);
    }

    public function testEmptyFinalBodyLeavesNoBytesFromTheRedirect(): void
    {
        $sink = Utils::streamFor();
        $response = $this->serve(['redirect', 'empty'])->getClient()->request('GET', '/', ['sink' => $sink]);

        self::assertSame('', (string) $response->getBody());
        self::assertSame(0, $sink->getSize());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testEmpty200AfterRedirectTruncatesTheFile(bool $limited): void
    {
        $path = $this->tempFile('previous contents');
        $client = $this->serve(['redirect', 'empty']);
        if ($limited) {
            $client = $client->withMaxResponseSize(64);
        }

        $response = $client->get('/', [
            'sink' => $path,
            'allow_redirects' => [
                'on_redirect' => static function () use ($path): void {
                    self::assertSame('redirecting', file_get_contents($path));
                },
            ],
        ]);

        self::assertSame(200, $response->status());
        self::assertSame('', file_get_contents($path));
    }

    public function testHttpErrorsStillWriteTheFinalErrorBody(): void
    {
        $sink = Utils::streamFor();
        try {
            $this->serve(['retry', 'error'])->retry(1, 0)->get('/', ['sink' => $sink, 'http_errors' => true]);
            self::fail('Expected a 400 error');
        } catch (RequestException $e) {
            $previous = $e->getPrevious();
            self::assertInstanceOf(BadResponseException::class, $previous);
            self::assertSame(400, $previous->getResponse()->getStatusCode());
            self::assertSame('bad', (string) $sink);
        }
    }

    public function testStreamHandlerDoesNotLeaveARedirectBodyInAFileAfterNoContent(): void
    {
        $path = $this->tempFile('');
        $client = $this->serve(['redirect', 'no-content'], new StreamHandler());
        $statuses = [];
        $response = $client->withMaxResponseSize(64)->get('/', [
            'sink' => $path,
            'on_headers' => static function ($response) use (&$statuses): void {
                $statuses[] = $response->getStatusCode();
            },
        ]);

        self::assertSame([302, 204], $statuses);
        self::assertSame(204, $response->status());
        self::assertSame('', file_get_contents($path));
    }

    public function testStandaloneNotModifiedDoesNotClearTheStreamHandlersCachedFile(): void
    {
        $path = $this->tempFile('cached');
        $response = $this->serve(['cached'], new StreamHandler())->get('/', ['sink' => $path]);

        self::assertSame(304, $response->status());
        self::assertSame('cached', file_get_contents($path));
    }

    public function testRedirectsDisabledWriteTheRedirectBodyDirectly(): void
    {
        $sink = Utils::streamFor();
        $response = $this->serve(['redirect'])->get('/', ['sink' => $sink, 'allow_redirects' => false]);

        self::assertSame(302, $response->status());
        self::assertSame('redirecting', (string) $sink);
    }

    public function testReplacedBodyCannotExceedTheSizeLimitWhenCopiedToTheSink(): void
    {
        $sink = Utils::streamFor();
        $client = $this->serve(['ok'])->withMaxResponseSize(2)->withMiddleware(
            Middleware::mapResponse(static fn($response) => $response->withBody(Utils::streamFor('expanded')))
        );

        try {
            $client->get('/', ['sink' => $sink]);
            self::fail('Expected the expanded body to exceed the limit');
        } catch (ResponseTooLargeException $e) {
            self::assertSame(2, $e->getLimit());
            self::assertSame(0, $sink->getSize());
        }
    }

    public function testFailedWriteRejectsTheRequestWithoutRetryingTheTransfer(): void
    {
        $writes = 0;
        $sink = FnStream::decorate(Utils::streamFor(), [
            'write' => static function () use (&$writes): int {
                ++$writes;
                return 0;
            },
        ]);
        try {
            $this->serve(['ok'])->retry(1, 0)->get('/', ['sink' => $sink]);
            self::fail('Expected the write to fail');
        } catch (RequestException $e) {
            self::assertInstanceOf(ResponseException::class, $e->getPrevious());
            self::assertSame(1, $writes);
        }
    }

    public function testShortWritesCountOnlyTheBytesAcceptedByTheSink(): void
    {
        $target = Utils::streamFor();
        $sink = FnStream::decorate($target, [
            'write' => static fn(string $chunk): int => $target->write(substr($chunk, 0, 1)),
        ]);

        $response = $this->serve(['ok'])->withMaxResponseSize(2)->get('/', ['sink' => $sink]);

        self::assertSame('ok', $response->body());
        self::assertSame('ok', (string) $target);
    }

    #[RequiresPhpExtension('curl')]
    #[RequiresPhpExtension('zlib')]
    public function testCurlLimitsDecodedFileWritesEvenWhenStreamingWasRequested(): void
    {
        $path = $this->tempFile('');
        // Exercise Guzzle's default cURL fallback in the CI run without allow_url_fopen.
        $handler = ini_get('allow_url_fopen') ? new CurlHandler() : null;
        $client = $this->serve(['gzip'], $handler)->withMaxResponseSize(5);

        try {
            $client->get('/', ['stream' => true, 'sink' => $path]);
            self::fail('The download must stop before the response is returned');
        } catch (ResponseTooLargeException $e) {
            self::assertSame(5, $e->getLimit());
            self::assertLessThanOrEqual(5, filesize($path));
        }
    }

    #[RequiresPhpExtension('curl')]
    public function testCurlLimitsItsOwnBufferBeforeResolvingAStreamingRequest(): void
    {
        $handler = ini_get('allow_url_fopen') ? new CurlMultiHandler() : null;
        $client = $this->serve(['unknown-length'], $handler)->withMaxResponseSize(5);
        $promise = $client->getAsync('/', ['stream' => true]);

        $this->expectException(ResponseTooLargeException::class);
        $promise->wait();
    }

    #[RequiresPhpExtension('curl')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCurlCopiesOnlyTheFinalBodyWhenStreamingWasRequested(bool $limited): void
    {
        $handler = ini_get('allow_url_fopen') ? new CurlHandler() : null;
        $client = $this->serve(['retry', 'ok'], $handler)->retry(1, 0);
        if ($limited) {
            $client = $client->withMaxResponseSize(11);
        }
        $sink = Utils::streamFor();
        $response = $client->get('/', ['stream' => true, 'sink' => $sink]);

        self::assertSame('ok', (string) $sink);
        self::assertSame('ok', $response->body());
    }

    public function testStreamHandlerStillLeavesTheBodyForTheCallerToRead(): void
    {
        $client = $this->serve(['unknown-length'], new StreamHandler())->withMaxResponseSize(5);
        $sink = Utils::streamFor();
        $body = $client->get('/', ['stream' => true, 'sink' => $sink])->toPsrResponse()->getBody();

        self::assertSame(0, $sink->getSize());
        self::assertSame('unann', $body->read(5));
        $this->expectException(ResponseTooLargeException::class);
        $body->read(1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStreamHandlerIgnoresTheSinkEvenForASeekableEmptyBody(bool $limited): void
    {
        $client = $this->serve(['no-content'], new StreamHandler());
        if ($limited) {
            $client = $client->withMaxResponseSize(5);
        }
        $sink = Utils::streamFor('untouched');
        $response = $client->get('/', ['stream' => true, 'sink' => $sink]);

        self::assertSame(204, $response->status());
        self::assertSame('', $response->body());
        self::assertSame('untouched', (string) $sink);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCustomRetryWithRedirectsDisabledWritesOnlyTheFinalBody(bool $customStack): void
    {
        $retry = Middleware::retry(
            static fn(int $attempt): bool => $attempt === 0,
            static fn(): int => 0
        );
        if ($customStack) {
            $stack = HandlerStack::create();
            $stack->push($retry);
            $client = $this->serve(['retry', 'ok'], $stack);
        } else {
            $client = $this->serve(['retry', 'ok'])->withMiddleware($retry);
        }
        $sink = Utils::streamFor();
        $response = $client->get('/', ['allow_redirects' => false, 'sink' => $sink]);

        self::assertSame(200, $response->status());
        self::assertSame('ok', (string) $sink);
        self::assertSame($sink, $response->toPsrResponse()->getBody());
    }

    #[TestWith(['unknown-length'])]
    #[TestWith(['gzip'])]
    #[RequiresPhpExtension('zlib')]
    public function testStreamHandlerCountsDecodedWritesToAStringWrapper(string $step): void
    {
        $client = $this->serve([$step], new StreamHandler())->withMaxResponseSize(5);
        ob_start();
        try {
            $client->get('/', ['sink' => 'php://output', 'allow_redirects' => false]);
            self::fail('Expected the unannounced body to exceed the limit');
        } catch (ResponseTooLargeException $e) {
            self::assertSame(5, $e->getLimit());
        } finally {
            $output = ob_get_clean();
        }
        self::assertLessThanOrEqual(5, strlen($output));
    }

    public function testOutputWrapperDoesNotPublishDiscardedAttempts(): void
    {
        $client = $this->serve(['retry', 'ok'], new StreamHandler())->retry(1, 0)->withMaxResponseSize(12);
        ob_start();
        try {
            $client->get('/', ['sink' => 'php://output']);
        } finally {
            $output = ob_get_clean();
        }
        self::assertSame('ok', $output);
    }

    public function testIntermediateResponsesAreStillSizeLimited(): void
    {
        $sink = Utils::streamFor();
        try {
            $this->serve(['redirect'])->withMaxResponseSize(2)->get('/', ['sink' => $sink]);
            self::fail('Expected the redirect body to exceed the limit');
        } catch (ResponseTooLargeException $e) {
            self::assertSame(2, $e->getLimit());
            self::assertSame(0, $sink->getSize());
        }
    }

    /** @param list<string> $steps */
    private function serve(array $steps, ?callable $handler = null): HttpClient
    {
        if ($handler instanceof StreamHandler && !ini_get('allow_url_fopen')) {
            self::markTestSkipped('The PHP HTTP stream wrapper requires allow_url_fopen');
        }

        $this->server = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/sink-server.php', ...$steps],
            [1 => ['pipe', 'w'], 2 => STDERR],
            $pipes
        );
        self::assertIsResource($this->server);
        $address = fgets($pipes[1]);
        fclose($pipes[1]);
        self::assertIsString($address);
        return HttpClient::create('http://' . trim($address), [
            'handler' => $handler,
            'proxy' => '',
            'timeout' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        parent::tearDown();
    }
}
