<?php

declare(strict_types=1);

namespace Solo\HttpClient\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;
use Solo\HttpClient\HttpClient;

/**
 * Issue #9: a custom "handler" was silently replaced, so MockHandler and custom middleware did not work.
 * Review: every clone created its own default handler, losing connection reuse.
 */
final class HandlerTest extends TestCase
{
    public function testCustomHandlerIsHonored(): void
    {
        $client = new HttpClient('https://api.test', ['handler' => new MockHandler([self::ok('FROM-MOCK')])]);

        self::assertSame('FROM-MOCK', $client->get('/')->body());
    }

    public function testCustomHandlerStackIsHonoredAndNotMutated(): void
    {
        $stack = HandlerStack::create($this->recordingHandler([self::ok(), self::ok()]));

        (new HttpClient('https://api.test', ['handler' => $stack]))
            ->retry(1)
            ->withToken('t')
            ->withLogging(static function (string $m): void {
            })
            ->get('/');

        self::assertCount(1, $this->sent);
        self::assertTrue($this->sentRequest()->hasHeader('Authorization'));

        // The caller's stack got none of the client's layers: a plain Guzzle client sends no token.
        (new Client(['handler' => $stack]))->request('GET', 'https://api.test/');
        self::assertCount(2, $this->sent);
        self::assertFalse($this->sentRequest(1)->hasHeader('Authorization'));
    }

    public function testWithMiddlewareIsApplied(): void
    {
        $this->client([self::ok()])
            ->withMiddleware(Middleware::mapRequest(
                static fn(RequestInterface $r) => $r->withHeader('X-Signed', 'yes')
            ), 'signer')
            ->get('/');

        self::assertSame('yes', $this->sentRequest()->getHeaderLine('X-Signed'));
    }

    public function testDefaultHandlerIsSharedAcrossClones(): void
    {
        $original = HttpClient::create('https://api.test');
        $clones = [$original->withToken('a'), $original->timeout(3), $original->retry()->withHeaders(['X' => '1'])];

        $handlerOf = static fn(HttpClient $client): mixed => (fn() => $this->handler)->call($client);

        self::assertIsCallable($handlerOf($original));
        foreach ($clones as $clone) {
            self::assertSame($handlerOf($original), $handlerOf($clone));
        }
    }

    public function testDefaultTransportOptionsReachOneHandlerSharedByClones(): void
    {
        $calls = [];
        Utils::setDefaultHandlerFactory(static function (array $options) use (&$calls): MockHandler {
            $calls[] = $options;
            return new MockHandler([self::ok('first'), self::ok('second')]);
        });

        try {
            $options = [
                'max_idle_handles' => 2,
                'max_total_connections' => 5,
                'max_host_connections' => 3,
                'multiplex' => 'none',
                'transport_sharing' => 'handler_prefer',
            ];
            $client = new HttpClient('https://api.test', $options);
            self::assertSame('first', $client->get('/')->body());
            self::assertSame('second', $client->timeout(2)->get('/')->body());
            self::assertSame('none', $client->getConfig('multiplex'));
            self::assertCount(1, $calls);
            self::assertEquals($options, $calls[0]);
        } finally {
            Utils::setDefaultHandlerFactory(null);
        }
    }

    public function testPublicHostGuardRequiresConnectionPinning(): void
    {
        if (!\defined('CURLOPT_CONNECT_TO')) {
            $this->expectException(\LogicException::class);
        }
        self::assertInstanceOf(HttpClient::class, $this->client([])->withPublicHostsOnly());
    }

    public function testNonCallableHandlerIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HttpClient('', ['handler' => 'not-a-function']);
    }
}
