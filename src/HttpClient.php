<?php

declare(strict_types=1);

namespace Solo\HttpClient;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Multiplexing;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use GuzzleHttp\Utils;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use Solo\HttpClient\Internal\CallbackLogger;
use Solo\HttpClient\Internal\Credentials;
use Solo\HttpClient\Internal\FinalResponseSink;
use Solo\HttpClient\Internal\Headers;
use Solo\HttpClient\Internal\Multipart;
use Solo\HttpClient\Internal\PublicHostGuard;
use Solo\HttpClient\Internal\RedactingFormatter;
use Solo\HttpClient\Internal\Redactor;
use Solo\HttpClient\Internal\ResponseSizeLimit;
use Solo\HttpClient\Internal\RetryPolicy;
use Solo\HttpClient\Internal\TransferErrors;

/**
 * Immutable: timeout(), retry() and with*() return a new instance and never change the current one.
 *
 * Parameters that can carry secrets (URIs, options, headers, credentials) are marked #[\SensitiveParameter],
 * so stack traces show them as SensitiveParameterValue even when zend.exception_ignore_args is off.
 */
class HttpClient implements ClientInterface
{
    /** Built on first use; every clone starts without one, so a chain of with*() calls builds a single client. */
    private ?Client $client = null;
    /** @var array<string, mixed> */
    private array $config;
    /** @var callable Created once and shared by all clones, so connections are reused across copies */
    private $handler;
    /** Origin that client-wide credentials are bound to; null when base_uri is not set */
    private ?UriInterface $origin;
    /** @var list<array{callable, string}> */
    private array $middlewares = [];
    private ?Credentials $credentials = null;
    private ?RetryPolicy $retryMiddleware = null;
    private ?LoggerInterface $logger = null;
    private Redactor $redactor;
    private ?PublicHostGuard $publicHostGuard = null;
    private ?ResponseSizeLimit $responseSizeLimit = null;

    /**
     * @param array<string, mixed> $config Guzzle options; a custom "handler" is honored
     */
    public function __construct(
        #[\SensitiveParameter] string $baseUri = '',
        #[\SensitiveParameter] array $config = []
    ) {
        $config = array_merge([
            'base_uri' => $baseUri,
            'timeout' => 30,
            'http_errors' => false,
        ], $config);

        $handler = $config['handler'] ?? self::defaultHandler($config);
        if (!is_callable($handler)) {
            throw new \InvalidArgumentException('Handler must be callable');
        }
        $headers = $config['headers'] ?? [];
        if (!is_array($headers)) {
            throw new \InvalidArgumentException('Headers must be an array');
        }
        unset($config['handler'], $config['headers']);

        $baseUri = $config['base_uri'];
        $this->origin = ($baseUri instanceof UriInterface || is_string($baseUri)) && (string) $baseUri !== ''
            ? Psr7Utils::uriFor($baseUri)
            : null;
        $this->redactor = new Redactor();
        $this->handler = $handler;
        $this->config = $config;
        $this->applyHeaders($headers);
        $credentials = Credentials::fromOption($config['auth'] ?? null);
        if ($credentials !== null) {
            $this->credentials = $credentials;
            unset($this->config['auth']);
        }

        // Built eagerly here (unlike clones), so invalid config fails at construction.
        $this->client();
    }

    public function __clone()
    {
        $this->client = null;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function create(
        #[\SensitiveParameter] string $baseUri = '',
        #[\SensitiveParameter] array $config = []
    ): self {
        return new self($baseUri, $config);
    }

    public function timeout(int|float $seconds): static
    {
        $clone = clone $this;
        $clone->config['timeout'] = $seconds;
        return $clone;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function withHeaders(#[\SensitiveParameter] array $headers): static
    {
        $clone = clone $this;
        $clone->applyHeaders($headers);
        return $clone;
    }

    /**
     * The token is sent only to the origin of base_uri (or everywhere when base_uri is empty).
     */
    public function withToken(#[\SensitiveParameter] string $token, string $type = 'Bearer'): static
    {
        return $this->withHeaders(['Authorization' => "{$type} {$token}"]);
    }

    /**
     * Credentials are sent only to the origin of base_uri (or everywhere when base_uri is empty).
     */
    public function withBasicAuth(
        #[\SensitiveParameter] string $username,
        #[\SensitiveParameter] string $password
    ): static {
        return $this->withHeaders(['Authorization' => Credentials::basicAuthorization($username, $password)]);
    }

    /**
     * Retries are off by default. GET, HEAD, OPTIONS, TRACE, PUT and DELETE are retried on network errors,
     * 429 and 5xx. POST and PATCH are retried only on 429 or when the connection was never established,
     * unless $retryNonIdempotent is true (use it only with idempotency keys).
     */
    public function retry(
        int $maxRetries = 3,
        int $delayMs = 1000,
        int $maxDelayMs = 30000,
        bool $retryNonIdempotent = false
    ): static {
        if ($maxRetries < 0 || $delayMs < 0 || $maxDelayMs < 0) {
            throw new \InvalidArgumentException('Retry parameters must not be negative');
        }

        $clone = clone $this;
        $clone->retryMiddleware = $maxRetries > 0
            ? new RetryPolicy($maxRetries, $delayMs, $maxDelayMs, $retryNonIdempotent)
            : null;
        return $clone;
    }

    /**
     * A PSR-3 logger receives "info" for responses and "error" for failed transfers.
     * Query values and URI credentials are redacted; secrets in the URL path need withRedaction().
     */
    public function withLogging(LoggerInterface|callable|null $logger = null): static
    {
        $clone = clone $this;
        $clone->logger = $logger instanceof LoggerInterface ? $logger : new CallbackLogger($logger);
        return $clone;
    }

    /**
     * Mask values (e.g. a token embedded in the URL path) in logs and exception messages.
     */
    public function withRedaction(#[\SensitiveParameter] string ...$secrets): static
    {
        $clone = clone $this;
        $clone->redactor = $this->redactor->withSecrets(...$secrets);
        return $clone;
    }

    /**
     * Add a Guzzle middleware (see GuzzleHttp\Middleware).
     */
    public function withMiddleware(callable $middleware, string $name = ''): static
    {
        $clone = clone $this;
        $clone->middlewares[] = [$middleware, $name];
        return $clone;
    }

    /**
     * Sends requests only to public IP addresses, for URLs that come from users. A host that is not a public
     * address and does not resolve to one is refused with BlockedHostException before anything is sent. Every
     * redirect hop and every retry is checked, and the connection is pinned to the checked address with
     * CURLOPT_CONNECT_TO, so DNS rebinding cannot swap in another one. Requires the cURL extension.
     *
     * @param (callable(string): list<string>)|null $resolver Returns the IP addresses of a host name; by default
     *     its A records from DNS, and its AAAA records when no A record is public
     */
    public function withPublicHostsOnly(?callable $resolver = null): static
    {
        $guard = new PublicHostGuard($resolver);
        $clone = clone $this;
        $clone->publicHostGuard = $guard;
        return $clone;
    }

    /**
     * Refuses a response whose body is larger than $bytes with ResponseTooLargeException: by its Content-Length as
     * soon as the headers arrive, otherwise once the body goes past the limit, counted after decoding. A refused
     * response is not retried.
     */
    public function withMaxResponseSize(int $bytes): static
    {
        $limit = new ResponseSizeLimit($bytes);
        $clone = clone $this;
        $clone->responseSizeLimit = $limit;
        return $clone;
    }

    /**
     * @param array<array-key, mixed> $data Scalars, Stringable, streams, File objects or nested arrays
     */
    public function postMultipart(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $data
    ): HttpResponse {
        return $this->request('POST', $uri, ['multipart' => Multipart::fields($data)]);
    }

    /**
     * @param array<array-key, mixed> $data Scalars, Stringable, streams, File objects or nested arrays
     */
    public function putMultipart(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $data
    ): HttpResponse {
        return $this->request('PUT', $uri, ['multipart' => Multipart::fields($data)]);
    }

    /**
     * @param array<array-key, mixed> $data Scalars, Stringable, streams, File objects or nested arrays
     */
    public function patchMultipart(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $data
    ): HttpResponse {
        return $this->request('PATCH', $uri, ['multipart' => Multipart::fields($data)]);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function get(#[\SensitiveParameter] string $uri, #[\SensitiveParameter] array $options = []): HttpResponse
    {
        return $this->request('GET', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function head(#[\SensitiveParameter] string $uri, #[\SensitiveParameter] array $options = []): HttpResponse
    {
        return $this->request('HEAD', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function post(#[\SensitiveParameter] string $uri, #[\SensitiveParameter] array $options = []): HttpResponse
    {
        return $this->request('POST', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function put(#[\SensitiveParameter] string $uri, #[\SensitiveParameter] array $options = []): HttpResponse
    {
        return $this->request('PUT', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function patch(#[\SensitiveParameter] string $uri, #[\SensitiveParameter] array $options = []): HttpResponse
    {
        return $this->request('PATCH', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function delete(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): HttpResponse {
        return $this->request('DELETE', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function getAsync(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): PromiseInterface {
        return $this->requestAsync('GET', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function headAsync(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): PromiseInterface {
        return $this->requestAsync('HEAD', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function postAsync(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): PromiseInterface {
        return $this->requestAsync('POST', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function putAsync(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): PromiseInterface {
        return $this->requestAsync('PUT', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function patchAsync(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): PromiseInterface {
        return $this->requestAsync('PATCH', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function deleteAsync(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): PromiseInterface {
        return $this->requestAsync('DELETE', $uri, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(
        string $method,
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): HttpResponse {
        return self::await($this->requestAsync($method, $uri, array_merge($options, ['synchronous' => true])));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function requestAsync(
        string $method,
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options = []
    ): PromiseInterface {
        return $this->dispatch(
            static fn(Client $client, #[\SensitiveParameter] array $options): PromiseInterface =>
                // @phpstan-ignore argument.type (Guzzle validates the request options)
                $client->requestAsync($method, $uri, $options),
            $options
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    public function send(
        #[\SensitiveParameter] RequestInterface $request,
        #[\SensitiveParameter] array $options = []
    ): HttpResponse {
        return self::await($this->sendAsync($request, array_merge($options, ['synchronous' => true])));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function sendAsync(
        #[\SensitiveParameter] RequestInterface $request,
        #[\SensitiveParameter] array $options = []
    ): PromiseInterface {
        return $this->dispatch(
            static fn(Client $client, #[\SensitiveParameter] array $options): PromiseInterface =>
                // @phpstan-ignore argument.type (Guzzle validates the request options)
                $client->sendAsync($request, $options),
            $options
        );
    }

    /**
     * PSR-18: returns the response for any status code; throws only on transfer errors.
     */
    #[\Override]
    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        return $this->send($request, ['allow_redirects' => false, 'http_errors' => false])->toPsrResponse();
    }

    /** Keep the internal auth marker out of the public configuration. */
    public function getConfig(?string $option = null): mixed
    {
        $value = $this->client()->getConfig($option);
        if ($option === null && is_array($value) && ($value['auth'] ?? null) === Credentials::USE_CLIENT_AUTH) {
            unset($value['auth']);
        }

        return $option === 'auth' && $value === Credentials::USE_CLIENT_AUTH ? null : $value;
    }

    /**
     * Guzzle's magic request methods (e.g. $client->options()) are not proxied: they would bypass
     * exception wrapping and accept any string as an HTTP method.
     *
     * @param array<int, mixed> $arguments
     */
    public function __call(string $name, #[\SensitiveParameter] array $arguments): never
    {
        throw new \BadMethodCallException("Method {$name} does not exist");
    }

    public function getClient(): Client
    {
        return $this->client();
    }

    /**
     * Guzzle consumes these options when creating its default transport. Once we supply our own stack
     * it treats the transport as custom and rejects connection limits. Create it just once for all clones.
     *
     * @param array<string, mixed> $config
     */
    private static function defaultHandler(#[\SensitiveParameter] array &$config): callable
    {
        $options = [];
        foreach (['max_host_connections', 'max_total_connections', 'max_idle_handles', 'transport_sharing'] as $key) {
            if (isset($config[$key])) {
                $options[$key] = $config[$key];
                unset($config[$key]);
            }
        }

        // Only NONE configures the transport. It also remains a request default.
        if (($config['multiplex'] ?? null) === Multiplexing::NONE) {
            $options['multiplex'] = Multiplexing::NONE;
        }

        return Utils::chooseHandler($options);
    }

    private function client(): Client
    {
        return $this->client ??= $this->buildClient();
    }

    private function buildClient(): Client
    {
        $stack = $this->handler instanceof HandlerStack
            ? clone $this->handler
            : HandlerStack::create($this->handler);

        // A custom middleware or stack can retry even when our own retry policy is off.
        $mayRetry = $this->retryMiddleware !== null
            || $this->middlewares !== []
            || $this->handler instanceof HandlerStack;
        $stack->unshift(new FinalResponseSink($mayRetry, $this->responseSizeLimit), 'solo_sink');

        $config = $this->config;
        $config['handler'] = $stack;
        if ($this->credentials !== null) {
            $config['auth'] ??= Credentials::USE_CLIENT_AUTH;
            // Outer layer: credentials are added once, to the initial request only, so Guzzle's
            // redirect middleware strips them on cross-origin hops.
            $stack->unshift($this->credentials->middleware($this->origin), 'solo_auth');
        }

        // Outermost layer: every failure leaves the stack already redacted, including the previous chain,
        // so it is safe to log even when taken from getClient() directly.
        $stack->unshift(TransferErrors::middleware($this->redactor), 'solo_redact');

        foreach ($this->middlewares as [$middleware, $name]) {
            $stack->push($middleware, $name);
        }

        if ($this->retryMiddleware !== null) {
            $stack->push($this->retryMiddleware, 'solo_retry');
        }

        if ($this->logger !== null) {
            $stack->push(Middleware::log($this->logger, new RedactingFormatter($this->redactor)), 'solo_log');
        }

        $stack->push(FinalResponseSink::bufferAttempt(...), 'solo_buffer_attempt');

        if ($this->responseSizeLimit !== null) {
            // Inside retries, so every attempt counts from zero, and a refusal reaches them as it is.
            $stack->push($this->responseSizeLimit, 'solo_max_response_size');
        }

        if ($this->publicHostGuard !== null) {
            // Innermost layer: every attempt of every redirect hop is checked and pinned as it reaches the handler.
            $stack->push($this->publicHostGuard->middleware($this->redactor), 'solo_public_hosts');
        }

        // Guzzle validates the client options when the client is built.
        // @phpstan-ignore argument.type
        return new Client($config);
    }

    /**
     * Single path of every request: checks per-request headers, prepares the multipart option, turns
     * synchronous throws and rejections into the client's exceptions, and responses into HttpResponse.
     *
     * @param callable(Client, array<string, mixed>): PromiseInterface $start
     * @param array<string, mixed> $options
     */
    private function dispatch(callable $start, #[\SensitiveParameter] array $options): PromiseInterface
    {
        if (isset($options['headers']) && is_array($options['headers'])) {
            Headers::validate($options['headers']);
        }
        if (isset($options['multipart']) && is_array($options['multipart'])) {
            $options['multipart'] = Multipart::prepare($options['multipart']);
        }

        $redactor = $this->redactor;

        try {
            $promise = $start($this->client(), $options);
        } catch (GuzzleException $e) {
            $promise = Create::rejectionFor($e);
        } catch (MalformedUriException $e) {
            $promise = Create::rejectionFor(TransferErrors::malformedUri($e, $redactor));
        }

        return $promise->then(
            static fn(mixed $result): mixed => $result instanceof ResponseInterface
                ? new HttpResponse($result)
                : $result,
            static fn(#[\SensitiveParameter] mixed $reason): never => TransferErrors::reject($reason, $redactor)
        );
    }

    private static function await(PromiseInterface $promise): HttpResponse
    {
        /** @var HttpResponse $response fulfilled by dispatch() */
        $response = $promise->wait();
        return $response;
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    private function applyHeaders(#[\SensitiveParameter] array $headers): void
    {
        /** @var array<array-key, string|list<string>> $existing */
        $existing = $this->config['headers'] ?? [];

        [$this->config['headers'], $authorization] = Headers::mergeDefaults($existing, $headers);
        if ($authorization !== null) {
            $this->credentials = Credentials::header($authorization);
        }
    }
}
