<?php

declare(strict_types=1);

namespace Zephyrus\Http;

use Zephyrus\Routing\Route;
use Zephyrus\Routing\RouteMatch;
use Zephyrus\Upload\FileUpload;
use Zephyrus\Upload\UploadException;

/** Immutable HTTP request: every with*() method returns a copy. */
final readonly class Request
{
    /** Set to true when no route matched: a validating middleware passes it through, a decorating one ignores it. */
    public const ATTRIBUTE_UNMATCHED_ROUTE = '_zephyrus.unmatched_route';

    /** Read by default from a trusted proxy. Each is safe only when the nearest proxy writes it on every request. */
    public const TRUSTED_HEADERS_DEFAULT = [
        'x-forwarded-for',
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-port',
    ];

    /** Every forwarding header this class can read; the configuration refuses any other name. */
    public const TRUSTED_HEADERS_SUPPORTED = [
        'x-forwarded-for',
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-port',
        'forwarded',
        'x-real-ip',
        'cf-connecting-ip',
        'x-client-ip',
    ];

    /** The body read limit of fromGlobals() and the default of security.maxBodySize: 2 MB. */
    public const int MAX_BODY_SIZE_DEFAULT = 2_097_152;

    private const SCHEME_PATTERN = '#^[a-zA-Z][a-zA-Z0-9+.\-]*://#';

    private const HTTP_URL_PATTERN = '#^(https?)://#i';

    /** @var array<int|string, mixed> */
    public array $query;
    /** @var array<string, FileUpload|array<int, FileUpload>> */
    public array $files;
    private Uri $uri;
    private RequestBody $body;
    private HeaderBag $headerBag;
    private CookieJar $cookieJar;

    /**
     * Reads a path without a leading "/" as rooted, and "*" as "/".
     *
     * @param RequestBody|array<string, mixed> $body
     * @param array<int|string, mixed>|null $query Null derives the query from the URI.
     * @param HeaderBag|array<string, mixed> $headers
     * @param CookieJar|array<string, string> $cookies
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $files Native $_FILES entries or FileUpload values.
     * @param array<string, string> $routeParameters Taken from the URL; the kernel also merges them into $attributes.
     */
    public function __construct(
        public string $method,
        Uri|string $uri,
        RequestBody|array $body = [],
        ?array $query = null,
        HeaderBag|array $headers = [],
        CookieJar|array $cookies = [],
        public array $attributes = [],
        array $files = [],
        public ?string $clientIp = null,
        string $rawBody = '',
        public array $routeParameters = [],
        private ?Route $matchedRoute = null,
    ) {
        $this->uri = self::canonicalizeUri($uri);
        $this->files = self::normalizeFileUploads($files);
        $this->query = $query ?? self::parseQueryString($this->uri->queryString());
        $this->body = $body instanceof RequestBody
            ? $body
            : new RequestBody($body, $rawBody);
        $this->headerBag = $headers instanceof HeaderBag
            ? $headers
            : new HeaderBag(self::normalizeHeaders($headers));
        $this->cookieJar = $cookies instanceof CookieJar
            ? $cookies
            : new CookieJar($cookies);
    }

    /**
     * Builds the request from the PHP superglobals, or from the arrays given in their place.
     * The nearest proxy must write each trusted header on every request, or the caller chooses its value.
     * A chunked or Content-Encoding body cut short, or a multipart POST cut in its text fields, can pass for complete.
     *
     * @param array<string, mixed>|null $server
     * @param array<string, mixed>|null $get
     * @param array<string, mixed>|null $post
     * @param array<string, string>|null $cookie
     * @param array<string, mixed>|null $files
     * @param string|null $rawBody Null reads php://input.
     * @param string[] $trustedProxies IP addresses or CIDR ranges; ['*'] trusts every peer and is for development only.
     * @param string[] $trustedHeaders Names read from a trusted proxy, in any case; an unknown one is ignored.
     * @param int $maxBodySize Read limit in bytes, 0 for none; post_max_size also caps a form POST.
     *
     * @throws \InvalidArgumentException When $maxBodySize is negative.
     */
    public static function fromGlobals(
        ?array $server = null,
        ?array $get = null,
        ?array $post = null,
        ?array $cookie = null,
        ?array $files = null,
        ?string $rawBody = null,
        array $trustedProxies = [],
        array $trustedHeaders = self::TRUSTED_HEADERS_DEFAULT,
        int $maxBodySize = self::MAX_BODY_SIZE_DEFAULT,
    ): self {
        if ($maxBodySize < 0) {
            throw new \InvalidArgumentException('Maximum body size must be 0 (unlimited) or a positive byte count.');
        }

        $server = $server ?? $_SERVER;
        $get    = $get    ?? $_GET;
        $post   = $post   ?? $_POST;
        $cookie = $cookie ?? $_COOKIE;
        $files  = $files  ?? $_FILES;

        $serverMethod   = (string) ($server['REQUEST_METHOD'] ?? 'GET');
        $method         = strtoupper($serverMethod);
        $headers        = self::extractHeadersFromServer($server);
        $headerBag      = new HeaderBag($headers);
        $remoteAddr     = self::normalizeIp(isset($server['REMOTE_ADDR']) ? (string) $server['REMOTE_ADDR'] : null);
        $trustForwarded = self::isProxyTrusted($remoteAddr, $trustedProxies);
        // An untrusted peer yields an empty header allowlist, so downstream code checks one gate.
        $trusted = $trustForwarded ? self::normalizeTrustedHeaders($trustedHeaders) : [];
        $uri     = self::buildUri($server, $trusted, $trustedProxies);
        $clientIp = self::resolveClientIp($server, $headers, $trustForwarded, $trustedProxies, $trusted);

        $contentType   = $headers['content-type'] ?? null;
        $contentLength = $headers['content-length'] ?? null;
        $declared      = BodySize::declared($contentLength);
        $readLimit     = self::readLimit($maxBodySize, BodySize::postMaxSize($serverMethod, $contentType));
        $cut           = false;
        $raw           = self::readBody($rawBody, $declared, $readLimit, $cut);
        $malformed     = false;
        $parsedBody    = $cut ? [] : self::parseBody($method, $headers, $post, $raw, $malformed);
        $files         = self::normalizeFileUploads($files);
        $truncated     = $readLimit !== 0 && BodySize::measure($contentLength, $raw, $parsedBody, $files) > $readLimit;
        $rawToCompare  = $raw === '' && BodySize::phpConsumes($serverMethod, $contentType) ? null : $raw;
        $incomplete    = !$truncated && BodySize::isIncomplete($headerBag, $rawToCompare, $files);
        $parsedBody    = $truncated || $incomplete ? [] : $parsedBody;
        $raw           = $incomplete ? '' : $raw;
        $method        = self::resolveMethodOverride($method, $headers, $parsedBody);

        return new self(
            method:     $method,
            uri:        $uri,
            body:       new RequestBody($parsedBody, $raw, $malformed || $incomplete, $readLimit, $truncated),
            query:      $get,
            headers:    $headerBag,
            cookies:    new CookieJar($cookie),
            attributes: [],
            files:      $files,
            clientIp:   $clientIp,
        );
    }

    /**
     * Builds a request from plain arrays, for tests; it does not parse $rawBody.
     *
     * @param array<string, mixed> $body
     * @param array<int|string, mixed>|null $query Null derives the query from the URI.
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $files Native $_FILES entries or FileUpload values.
     *
     * @throws \InvalidArgumentException When a file field holds no readable upload.
     */
    public static function fromArray(
        string $method,
        string $uri,
        array $body = [],
        ?array $query = null,
        array $headers = [],
        array $cookies = [],
        array $attributes = [],
        array $files = [],
        ?string $clientIp = null,
        string $rawBody = '',
    ): self {
        return new self(
            method:     strtoupper($method),
            uri:        $uri,
            body:       new RequestBody($body, $rawBody),
            query:      $query,
            headers:    new HeaderBag(self::normalizeHeaders($headers)),
            cookies:    new CookieJar($cookies),
            attributes: $attributes,
            files:      self::normalizeFileUploads($files, strict: true),
            clientIp:   $clientIp,
        );
    }

    public function uri(): Uri
    {
        return $this->uri;
    }

    /**
     * Returns the path as sent, still percent-encoded, with a leading run of slashes collapsed.
     * Use it, not uri()->path(), for guards and allowlists; it keeps a trailing slash the router ignores by default.
     */
    public function path(): string
    {
        return self::collapseLeadingSlashes($this->uri->path());
    }

    public function body(): RequestBody
    {
        return $this->body;
    }

    public function headers(): HeaderBag
    {
        return $this->headerBag;
    }

    public function cookies(): CookieJar
    {
        return $this->cookieJar;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function file(string $field): ?FileUpload
    {
        return $this->filesOf($field)[0] ?? null;
    }

    /**
     * @return array<int, FileUpload>
     */
    public function filesOf(string $field): array
    {
        $entry = $this->files[$field] ?? null;

        if ($entry instanceof FileUpload) {
            return [$entry];
        }

        if (is_array($entry)) {
            return array_values(array_filter($entry, static fn (mixed $value): bool => $value instanceof FileUpload));
        }

        return [];
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /** Returns a value taken from the URL, or $default; unlike attribute(), never one a middleware published. */
    public function routeParameter(string $name, ?string $default = null): ?string
    {
        return $this->routeParameters[$name] ?? $default;
    }

    /**
     * Whether the URL supplied $name, even when a middleware later overwrote the attribute.
     * Check it before an authorisation decision on an attribute: a URL value says nothing about the caller.
     */
    public function isRouteParameter(string $name): bool
    {
        return array_key_exists($name, $this->routeParameters);
    }

    public function isMethod(string $method): bool
    {
        return $this->method === strtoupper($method);
    }

    /**
     * Returns the forwarded client when REMOTE_ADDR is a trusted proxy, REMOTE_ADDR otherwise.
     * When that is null, falls back to a valid `client_ip` attribute, then to $default.
     */
    public function clientIp(?string $default = null): ?string
    {
        if ($this->clientIp !== null) {
            return $this->clientIp;
        }

        $attributeValue = $this->attributes['client_ip'] ?? null;
        if (is_string($attributeValue)) {
            $normalized = self::normalizeIp($attributeValue);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return $default;
    }

    /** Reads the body first, then the query string. */
    public function getParameter(string $name, mixed $default = null): mixed
    {
        if ($this->body->has($name)) {
            return $this->body->get($name);
        }
        return $this->query[$name] ?? $default;
    }

    /**
     * Merges the query string and the body, which wins on a shared string key.
     *
     * @return array<int|string, mixed>
     */
    public function getParameters(): array
    {
        return array_merge($this->query, $this->body->all());
    }

    public function getHeader(string $name, ?string $default = null): ?string
    {
        return $this->headerBag->get($name, $default);
    }

    #[\NoDiscard]
    public function withAttribute(string $key, mixed $value): self
    {
        $attributes = $this->attributes;
        $attributes[$key] = $value;

        return new self(
            method:          $this->method,
            uri:             $this->uri,
            body:            $this->body,
            query:           $this->query,
            headers:         $this->headerBag,
            cookies:         $this->cookieJar,
            attributes:      $attributes,
            files:           $this->files,
            clientIp:        $this->clientIp,
            routeParameters: $this->routeParameters,
            matchedRoute:    $this->matchedRoute,
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    #[\NoDiscard]
    public function withAttributes(array $attributes): self
    {
        return new self(
            method:          $this->method,
            uri:             $this->uri,
            body:            $this->body,
            query:           $this->query,
            headers:         $this->headerBag,
            cookies:         $this->cookieJar,
            attributes:      array_merge($this->attributes, $attributes),
            files:           $this->files,
            clientIp:        $this->clientIp,
            routeParameters: $this->routeParameters,
            matchedRoute:    $this->matchedRoute,
        );
    }

    /**
     * Records values taken from the URL and merges them into $attributes.
     *
     * @param array<string, string> $parameters
     */
    #[\NoDiscard]
    public function withRouteParameters(array $parameters): self
    {
        return $this->withPublishedParameters($parameters, $this->matchedRoute);
    }

    /** Records the matched route and publishes its parameters, as withRouteParameters() does. */
    #[\NoDiscard]
    public function withMatchedRoute(RouteMatch $match): self
    {
        return $this->withPublishedParameters($match->parameters, $match->route);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function withPublishedParameters(array $parameters, ?Route $route): self
    {
        return new self(
            method:          $this->method,
            uri:             $this->uri,
            body:            $this->body,
            query:           $this->query,
            headers:         $this->headerBag,
            cookies:         $this->cookieJar,
            attributes:      array_merge($this->attributes, $parameters),
            files:           $this->files,
            clientIp:        $this->clientIp,
            routeParameters: array_merge($this->routeParameters, $parameters),
            matchedRoute:    $route,
        );
    }

    /** Returns the matched route, or null before routing and when none matched. */
    public function route(): ?Route
    {
        return $this->matchedRoute;
    }

    /**
     * @param  array<string, mixed> $server
     * @return array<string, string>
     */
    private static function extractHeadersFromServer(array $server): array
    {
        $headers = [];

        $unprefixed = ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'];
        foreach ($unprefixed as $key) {
            if (isset($server[$key]) && $server[$key] !== '') {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] = (string) $server[$key];
            }
        }

        foreach ($server as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }

        return $headers;
    }

    private static function canonicalizeUri(Uri|string $uri): Uri
    {
        if (!$uri instanceof Uri) {
            return new Uri(self::canonicalizeUrl(self::rootTarget($uri)));
        }

        $url = $uri->full();
        $isAbsolute = preg_match(self::SCHEME_PATTERN, $url) === 1;
        $target = $isAbsolute ? $url : self::rootTarget($url);
        $canonical = self::canonicalizeUrl($target);

        return $canonical === $url ? $uri : new Uri($canonical);
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function parseQueryString(string $queryString): array
    {
        parse_str(explode("\0", $queryString, 2)[0], $query);

        return $query;
    }

    private static function canonicalizeUrl(string $url): string
    {
        // Anchored, so the URL in "/redirect?to=http://elsewhere" is not read as a scheme.
        if (preg_match(self::SCHEME_PATTERN, $url, $matches) !== 1) {
            return self::collapseLeadingSlashes($url);
        }

        $authorityStart = strlen($matches[0]);
        $pathStart = $authorityStart + strcspn($url, '/?#', $authorityStart);

        return substr($url, 0, $pathStart) . self::collapseLeadingSlashes(substr($url, $pathStart));
    }

    /** parse_url() reads a leading "//token" as an authority, so path() and the router would disagree. */
    private static function collapseLeadingSlashes(string $requestUri): string
    {
        if (!str_starts_with($requestUri, '//')) {
            return $requestUri;
        }

        return '/' . ltrim($requestUri, '/');
    }

    private static function rootTarget(string $target): string
    {
        if (preg_match(self::HTTP_URL_PATTERN, $target) === 1) {
            return $target;
        }

        if ($target === '*') {
            return '/';
        }

        return str_starts_with($target, '/') ? $target : '/' . $target;
    }

    /**
     * An absolute-form target gives only its path and query, whatever the peer.
     *
     * @param array<string, mixed> $server
     * @param list<string> $trustedHeaders
     * @param string[] $trustedProxies
     */
    private static function buildUri(array $server, array $trustedHeaders = [], array $trustedProxies = []): string
    {
        $requestUri = (string) ($server['REQUEST_URI'] ?? '/');

        if (preg_match(self::HTTP_URL_PATTERN, $requestUri, $matches) === 1) {
            $authorityAndTarget = substr($requestUri, strlen($matches[0]));
            $requestUri = substr($authorityAndTarget, strcspn($authorityAndTarget, '/?#'));
        }

        $requestUri = self::rootTarget($requestUri);

        $forwarded = in_array('forwarded', $trustedHeaders, true)
            ? self::parseForwardedHeader(
                isset($server['HTTP_FORWARDED']) ? (string) $server['HTTP_FORWARDED'] : null,
                $trustedProxies,
            )
            : [];
        if ($forwarded === null) {
            $forwarded      = [];
            $trustedHeaders = [];
        }

        $https = isset($server['HTTPS']) && $server['HTTPS'] !== '' && $server['HTTPS'] !== 'off';

        $forwardedScheme = self::httpScheme($forwarded['proto'] ?? null)
            ?? (in_array('x-forwarded-proto', $trustedHeaders, true)
                ? self::httpScheme(self::nearestForwardedValue($server['HTTP_X_FORWARDED_PROTO'] ?? null))
                : null);

        $scheme = $forwardedScheme ?? ($https ? 'https' : 'http');

        $host = self::authorityHost($forwarded['host']
            ?? (in_array('x-forwarded-host', $trustedHeaders, true)
                ? self::nearestForwardedValue($server['HTTP_X_FORWARDED_HOST'] ?? null)
                : null)
            ?? (string) ($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? 'localhost'));

        if (!self::hasPort($host)) {
            // SERVER_PORT is the hop to the proxy, so it is ignored when a forwarded scheme is present.
            $port = self::portNumber($forwarded['port'] ?? null)
                ?? (in_array('x-forwarded-port', $trustedHeaders, true)
                    ? self::portNumber(self::nearestForwardedValue($server['HTTP_X_FORWARDED_PORT'] ?? null))
                    : null)
                ?? ($forwardedScheme === null
                    ? self::portNumber(isset($server['SERVER_PORT']) ? (string) $server['SERVER_PORT'] : null)
                    : null);

            if ($port !== null && !self::isDefaultPortForScheme($scheme, $port)) {
                $host .= ':' . $port;
            }
        }

        return $scheme . '://' . $host . $requestUri;
    }

    private static function hasPort(string $authority): bool
    {
        $closingBracket = strrpos($authority, ']');

        return str_contains($closingBracket === false ? $authority : substr($authority, $closingBracket + 1), ':');
    }

    /** A malformed host is percent-encoded whole, so it cannot add a path or a user to the URL. */
    private static function authorityHost(string $host): string
    {
        if (preg_match('/^(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._~-]+)(?::([0-9]+))?$/D', $host, $matches) !== 1) {
            return rawurlencode($host);
        }

        if (isset($matches[2]) && self::portNumber($matches[2]) === null) {
            return $matches[1];
        }

        return $host;
    }

    private static function portNumber(?string $port): ?string
    {
        if ($port === null || preg_match('/^[1-9][0-9]{0,4}$/D', $port) !== 1 || (int) $port > 65535) {
            return null;
        }

        return $port;
    }

    /** @return 'http'|'https'|null */
    private static function httpScheme(?string $scheme): ?string
    {
        $scheme = strtolower((string) $scheme);

        return in_array($scheme, ['http', 'https'], true) ? $scheme : null;
    }

    /** Reads at most one byte past a positive $maxBytes, enough to know the body goes over it. */
    private static function readBody(?string $injected, ?int $declared, int $maxBytes, bool &$cut): string
    {
        if ($maxBytes === 0) {
            return $injected ?? (string) file_get_contents('php://input');
        }

        if ($declared !== null && $declared > $maxBytes) {
            return '';
        }

        $readLimit = min($maxBytes, PHP_INT_MAX - 1) + 1;

        if ($injected === null) {
            $handle = fopen('php://input', 'rb');
            $raw = $handle === false ? '' : (string) stream_get_contents($handle, $readLimit);
            if ($handle !== false) {
                fclose($handle);
            }
        } else {
            $raw = substr($injected, 0, $readLimit);
        }

        $cut = strlen($raw) > $maxBytes;

        return $raw;
    }

    /** PHP drops or cuts the fields of a form POST past post_max_size. */
    private static function readLimit(int $maxBodySize, int $postMaxSize): int
    {
        return match (true) {
            $postMaxSize === 0 => $maxBodySize,
            $maxBodySize === 0 => $postMaxSize,
            default            => min($maxBodySize, $postMaxSize),
        };
    }

    /**
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>
     */
    private static function parseBody(
        string $method,
        array $headers,
        array $post,
        string $rawBody,
        bool &$malformed,
    ): array {
        if (in_array($method, ['GET', 'HEAD'], true)) {
            return [];
        }

        $contentType = $headers['content-type'] ?? '';

        if (self::isJsonContentType($contentType)) {
            if (trim($rawBody, " \t\n\r") === '') {
                return [];
            }

            try {
                $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $malformed = true;

                return [];
            }

            if (!is_array($decoded)) {
                $malformed = true;

                return [];
            }

            return $decoded;
        }

        if (
            str_contains($contentType, 'application/x-www-form-urlencoded') ||
            str_contains($contentType, 'multipart/form-data')
        ) {
            return $post;
        }

        return $post;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $parsedBody
     */
    private static function resolveMethodOverride(
        string $method,
        array $headers,
        array $parsedBody,
    ): string {
        if ($method !== 'POST') {
            return $method;
        }

        // Casting an array would raise a warning before the kernel's error handling exists.
        $bodyOverride = $parsedBody['_method'] ?? null;

        $override = $headers['x-http-method-override']
            ?? (is_scalar($bodyOverride) ? (string) $bodyOverride : null);

        if ($override === null) {
            return $method;
        }

        $candidate = strtoupper(trim($override));
        if (!in_array($candidate, ['PUT', 'PATCH', 'DELETE'], true)) {
            return $method;
        }

        return $candidate;
    }

    /**
     * A malformed Forwarded header yields null, not REMOTE_ADDR, so an allowlist denies it.
     *
     * @param array<string, mixed> $server
     * @param array<string, string> $headers
     * @param string[] $trustedProxies
     * @param list<string> $trustedHeaders
     */
    private static function resolveClientIp(
        array $server,
        array $headers,
        bool $trustForwarded = false,
        array $trustedProxies = [],
        array $trustedHeaders = [],
    ): ?string {
        $remoteAddr = self::normalizeIp(isset($server['REMOTE_ADDR']) ? (string) $server['REMOTE_ADDR'] : null);

        if (!$trustForwarded) {
            return $remoteAddr;
        }

        $chain = self::forwardedChain($headers, $trustedHeaders);
        if ($chain === null) {
            return null;
        }

        if ($chain !== []) {
            if ($remoteAddr !== null) {
                $chain[] = $remoteAddr;
            }

            return self::walkForwardedChain($chain, $trustedProxies);
        }

        // Safe only when the nearest proxy overwrites them, so they are not in TRUSTED_HEADERS_DEFAULT.
        foreach (['x-real-ip', 'cf-connecting-ip', 'x-client-ip'] as $header) {
            if (!in_array($header, $trustedHeaders, true)) {
                continue;
            }

            $ip = self::normalizeIp($headers[$header] ?? null);
            if ($ip !== null) {
                return $ip;
            }
        }

        return $remoteAddr;
    }

    /**
     * A malformed Forwarded header yields null: the caller must not fall back to another header.
     *
     * @param array<string, string> $headers
     * @param list<string> $trustedHeaders
     * @return list<string>|null Outermost first, without REMOTE_ADDR.
     */
    private static function forwardedChain(array $headers, array $trustedHeaders): ?array
    {
        $chain = [];

        $forwarded = in_array('forwarded', $trustedHeaders, true) ? ($headers['forwarded'] ?? null) : null;
        if (is_string($forwarded)) {
            $elements = self::splitOutsideQuotes($forwarded, ',');
            if ($elements === null) {
                return null;
            }

            foreach ($elements as $element) {
                $ip = self::normalizeIp(self::parseForwardedElement($element)['for'] ?? null);
                if ($ip !== null) {
                    $chain[] = $ip;
                }
            }
        }

        if ($chain !== []) {
            return $chain;
        }

        $forwardedFor = in_array('x-forwarded-for', $trustedHeaders, true)
            ? ($headers['x-forwarded-for'] ?? null)
            : null;
        if (is_string($forwardedFor)) {
            foreach (explode(',', $forwardedFor) as $candidate) {
                $ip = self::normalizeIp($candidate);
                if ($ip !== null) {
                    $chain[] = $ip;
                }
            }
        }

        return $chain;
    }

    /**
     * Scans from the right, where a conforming proxy appends: a caller can only prepend.
     *
     * @param list<string> $chain Outermost first.
     * @param string[] $trustedProxies
     */
    private static function walkForwardedChain(array $chain, array $trustedProxies): ?string
    {
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            if (!self::isProxyTrusted($chain[$i], $trustedProxies)) {
                return $chain[$i];
            }
        }

        // Every hop is trusted, so the outermost entry is the best answer available.
        return $chain[0] ?? null;
    }

    private static function normalizeIp(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value, " \t\n\r\0\x0B\"");
        if ($trimmed === '' || strtolower($trimmed) === 'unknown') {
            return null;
        }

        if (str_starts_with($trimmed, '[')) {
            $endBracket = strpos($trimmed, ']');
            if ($endBracket !== false) {
                $embedded = substr($trimmed, 1, $endBracket - 1);
                if (filter_var($embedded, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    return $embedded;
                }
            }
        }

        if (filter_var($trimmed, FILTER_VALIDATE_IP)) {
            return $trimmed;
        }

        $withoutPort = explode(':', $trimmed)[0] ?? '';
        if ($withoutPort !== '' && filter_var($withoutPort, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $withoutPort;
        }

        return null;
    }

    /**
     * @param array<mixed> $trustedHeaders
     * @return list<string>
     */
    private static function normalizeTrustedHeaders(array $trustedHeaders): array
    {
        $normalized = [];

        foreach ($trustedHeaders as $header) {
            if (!is_string($header)) {
                continue;
            }

            $name = strtolower(trim($header));
            if (!in_array($name, self::TRUSTED_HEADERS_SUPPORTED, true)) {
                continue;
            }

            if (!in_array($name, $normalized, true)) {
                $normalized[] = $name;
            }
        }

        return $normalized;
    }

    /**
     * @param string[] $trustedProxies
     */
    private static function isProxyTrusted(?string $remoteAddr, array $trustedProxies): bool
    {
        if ($trustedProxies === [] || $remoteAddr === null) {
            return false;
        }

        foreach ($trustedProxies as $trusted) {
            if ($trusted === '*') {
                return true;
            }

            if (IpRange::contains($trusted, $remoteAddr)) {
                return true;
            }
        }

        return false;
    }

    /** The last entry is the one the nearest proxy wrote; an empty one counts as absent. */
    private static function nearestForwardedValue(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = (string) $value;
        $lastComma = strrpos($value, ',');
        $last = trim($lastComma === false ? $value : substr($value, $lastComma + 1));

        return $last === '' ? null : strtolower($last);
    }

    /**
     * Read from the right, where a conforming proxy appends: a caller can only prepend.
     *
     * @param string[] $trustedProxies
     * @return array{proto?: string, host?: string, port?: string}|null Null when a quoted string is left open.
     */
    private static function parseForwardedHeader(?string $header, array $trustedProxies): ?array
    {
        $elements = self::splitOutsideQuotes($header ?? '', ',');
        if ($elements === null) {
            return null;
        }

        $parameters = [];
        for ($i = count($elements) - 1; $i >= 0; $i--) {
            if (trim($elements[$i]) === '') {
                continue;
            }

            $parameters = self::parseForwardedElement($elements[$i]);
            $for        = self::normalizeIp($parameters['for'] ?? null);
            if ($for === null || !self::isProxyTrusted($for, $trustedProxies)) {
                break;
            }
        }

        $result = [];
        foreach (['proto', 'host', 'port'] as $key) {
            if (isset($parameters[$key])) {
                $result[$key] = strtolower($parameters[$key]);
            }
        }

        return $result;
    }

    /** @return list<string>|null Null when a quoted string is left open. */
    private static function splitOutsideQuotes(string $value, string $separator): ?array
    {
        $parts    = [];
        $current  = '';
        $inQuotes = false;
        $length   = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];

            if ($inQuotes && $char === '\\' && $i + 1 < $length) {
                $current .= $char . $value[++$i];
                continue;
            }

            if ($char === '"') {
                $inQuotes = !$inQuotes;
            } elseif ($char === $separator && !$inQuotes) {
                $parts[]  = $current;
                $current  = '';
                continue;
            }

            $current .= $char;
        }

        if ($inQuotes) {
            return null;
        }

        $parts[] = $current;

        return $parts;
    }

    /** @return array<string, string> */
    private static function parseForwardedElement(string $element): array
    {
        $parameters = [];

        foreach (self::splitOutsideQuotes($element, ';') ?? [] as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, null);
            if ($name === null || $value === null) {
                continue;
            }

            $key = strtolower(trim($name));
            $normalizedValue = trim($value, " \t\n\r\0\x0B\"");
            if ($key === '' || $normalizedValue === '') {
                continue;
            }

            $parameters[$key] = $normalizedValue;
        }

        return $parameters;
    }

    private static function isDefaultPortForScheme(string $scheme, string $port): bool
    {
        $normalizedScheme = strtolower($scheme);

        return ($normalizedScheme === 'http' && $port === '80')
            || ($normalizedScheme === 'https' && $port === '443');
    }

    private static function isJsonContentType(string $contentType): bool
    {
        $normalized = strtolower($contentType);

        if ($normalized === '') {
            return false;
        }

        $mediaType = trim(substr($normalized, 0, strcspn($normalized, ';')));

        return $mediaType === 'application/json' || str_ends_with($mediaType, '+json');
    }

    /**
     * @param array<string, mixed> $files
     * @return array<string, FileUpload|array<int, FileUpload>>
     */
    private static function normalizeFileUploads(array $files, bool $strict = false): array
    {
        $normalized = [];

        foreach ($files as $field => $entry) {
            $uploads = self::uploadsOf($entry);

            if ($uploads === null) {
                if ($strict) {
                    throw new \InvalidArgumentException(sprintf('File field "%s" holds no readable upload.', $field));
                }

                continue;
            }

            $normalized[(string) $field] = $uploads;
        }

        return $normalized;
    }

    /**
     * @return FileUpload|list<FileUpload>|null Null when the entry is not an upload.
     */
    private static function uploadsOf(mixed $entry): FileUpload|array|null
    {
        if ($entry instanceof FileUpload) {
            return $entry;
        }

        if (!is_array($entry)) {
            return null;
        }

        $uploads = self::uploadObjectsOf($entry);
        if ($uploads !== null) {
            return $uploads;
        }

        try {
            $group = FileUpload::listFromPhpArray($entry);
        } catch (UploadException) {
            return null;
        }

        if ($group === []) {
            return null;
        }

        return count($group) === 1 ? $group[0] : $group;
    }

    /**
     * @param array<mixed> $entry
     * @return list<FileUpload>|null The FileUpload items, or null when there are none.
     */
    private static function uploadObjectsOf(array $entry): ?array
    {
        $uploads = array_values(array_filter($entry, static fn (mixed $item): bool => $item instanceof FileUpload));

        return $uploads === [] ? null : $uploads;
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }

        return $normalized;
    }
}
