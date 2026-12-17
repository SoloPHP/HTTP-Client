<?php

declare(strict_types=1);

namespace Solo\HttpClient\Tests;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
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
