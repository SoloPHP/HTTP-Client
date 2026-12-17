<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\MessageFormatterInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Log line format: "GET https://host/path?key=*** HTTP/1.1 200 1234 [error]".
 *
 * @internal
 */
final readonly class RedactingFormatter implements MessageFormatterInterface
{
    public function __construct(#[\SensitiveParameter] private Redactor $redactor)
    {
    }

    #[\Override]
    public function format(
        #[\SensitiveParameter] RequestInterface $request,
        ?ResponseInterface $response = null,
        ?\Throwable $error = null
    ): string {
        $line = sprintf(
            '%s %s HTTP/%s %s',
            $request->getMethod(),
            $this->redactor->uri($request->getUri()),
            $request->getProtocolVersion(),
            $response !== null ? (string) $response->getStatusCode() : '-'
        );

        if ($response !== null && $response->hasHeader('Content-Length')) {
            $line .= ' ' . $response->getHeaderLine('Content-Length');
        }

        if ($error !== null) {
            $line .= ' ' . $this->redactor->message($error->getMessage());
        }

        return $line;
    }
}
