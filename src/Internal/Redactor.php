<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;

/**
 * Removes credentials, query values and registered secrets from text that reaches logs or exception messages.
 *
 * @internal
 */
final class Redactor
{
    private const string MASK = '***';

    /**
     * An apostrophe can occur inside a URI, including in credentials and query values. Leave trailing
     * quotes and punctuation outside the match, so "fopen(https://host/x?k=v): failed" keeps its "):".
     */
    private const string URL_PATTERN = '~\b[a-z][a-z0-9+.\-]*://[^\s"`<>]*[^\s"\'`<>.,;:!?)]~i';

    /** @var array<array-key, string> Raw secrets and their URL-encoded forms, for strtr() */
    private array $replacements = [];

    public function withSecrets(#[\SensitiveParameter] string ...$secrets): self
    {
        $copy = clone $this;
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $forms = [$secret, rawurlencode($secret), urlencode($secret)];
                $copy->replacements += array_fill_keys($forms, self::MASK);
            }
        }

        return $copy;
    }

    public function uri(#[\SensitiveParameter] UriInterface $uri): string
    {
        $query = $uri->getQuery();
        if ($query !== '') {
            $pairs = array_map(
                static fn(string $pair): string => str_contains($pair, '=')
                    ? strstr($pair, '=', true) . '=' . self::MASK
                    : self::MASK,
                explode('&', $query)
            );
            $query = implode('&', $pairs);
        }

        return $this->secrets((string) $uri->withUserInfo('')->withQuery($query)->withFragment(''));
    }

    /**
     * Redacts every absolute URL found in the text (not only the request URI: redirect targets and
     * effective URLs appear in Guzzle messages too), then the registered secrets.
     */
    public function message(#[\SensitiveParameter] string $text): string
    {
        $text = (string) preg_replace_callback(
            self::URL_PATTERN,
            function (#[\SensitiveParameter] array $match): string {
                try {
                    return $this->uri(new Uri($match[0]));
                } catch (\InvalidArgumentException) {
                    // A malformed URL can still carry user info or a query string.
                    return self::MASK;
                }
            },
            $text
        );

        return $this->secrets($text);
    }

    /**
     * strtr() replaces the longest match first in a single pass, so overlapping secrets are fully masked.
     */
    public function secrets(#[\SensitiveParameter] string $text): string
    {
        return $this->replacements === [] ? $text : strtr($text, $this->replacements);
    }
}
