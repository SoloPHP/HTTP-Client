<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\Psr7\UriComparator;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * A single client credential, replaced as a unit when a copy gets a new Authorization header.
 *
 * @internal
 */
final readonly class Credentials
{
    // Guzzle removes null options before invoking middleware. A non-secret string default
    // survives only when the caller omitted auth, including requests through getClient().
    public const string USE_CLIENT_AUTH = self::class;

    /**
     * @param list<string>|null $authorization
     * @param array{string, string, 'digest'|'ntlm'}|null $auth
     */
    private function __construct(
        #[\SensitiveParameter] private ?array $authorization = null,
        #[\SensitiveParameter] private ?array $auth = null
    ) {
    }

    /**
     * @param list<string> $values
     */
    public static function header(#[\SensitiveParameter] array $values): self
    {
        return new self(authorization: $values);
    }

    public static function fromOption(#[\SensitiveParameter] mixed $auth): ?self
    {
        if (!is_array($auth) || !is_string($auth[0] ?? null) || !is_string($auth[1] ?? null)) {
            return null;
        }

        $type = $auth[2] ?? 'basic';
        $type = is_string($type) ? strtolower($type) : '';

        return match ($type) {
            'basic' => self::header([self::basicAuthorization($auth[0], $auth[1])]),
            'digest', 'ntlm' => new self(auth: [$auth[0], $auth[1], $type]),
            default => null,
        };
    }

    /**
     * RFC 7617: the user-id cannot contain a colon, and neither part can contain control characters.
     * Guzzle applies the same rule to its "auth" option.
     */
    public static function basicAuthorization(
        #[\SensitiveParameter] string $username,
        #[\SensitiveParameter] string $password
    ): string {
        if (str_contains($username, ':') || preg_match('/[\x00-\x1F\x7F]/', $username . $password) !== 0) {
            throw new \InvalidArgumentException(
                'Basic auth credentials must not contain control characters, and the username must not contain a colon'
            );
        }

        return 'Basic ' . base64_encode("{$username}:{$password}");
    }

    public function middleware(?UriInterface $origin): callable
    {
        return fn(callable $handler): callable => function (
            #[\SensitiveParameter] RequestInterface $request,
            #[\SensitiveParameter] array $options
        ) use (
            $handler,
            $origin
        ) {
            if (($options['auth'] ?? null) !== self::USE_CLIENT_AUTH) {
                return $handler($request, $options);
            }
            unset($options['auth']);

            if (
                $request->hasHeader('Authorization')
                || ($origin !== null && UriComparator::isCrossOrigin($origin, $request->getUri()))
            ) {
                return $handler($request, $options);
            }

            if ($this->authorization !== null) {
                $request = $request->withHeader('Authorization', $this->authorization);
            } elseif ($this->auth !== null) {
                // Guzzle can answer a Digest challenge even without cURL. Never put these credentials
                // in unscoped client defaults, where a foreign host could challenge for them.
                $curl = is_array($options['curl'] ?? null) ? $options['curl'] : [];
                if (!\defined('CURLOPT_HTTPAUTH')) {
                    $options['auth'] = $this->auth;
                } elseif (!isset($curl[\CURLOPT_HTTPAUTH])) {
                    [$username, $password, $type] = $this->auth;
                    $curl[\CURLOPT_HTTPAUTH] = $type === 'digest' ? \CURLAUTH_DIGEST : \CURLAUTH_NTLM;
                    $curl[\CURLOPT_USERPWD] = "{$username}:{$password}";
                    $options['curl'] = $curl;
                }
            }

            return $handler($request, $options);
        };
    }
}
