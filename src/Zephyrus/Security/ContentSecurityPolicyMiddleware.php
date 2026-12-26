<?php

declare(strict_types=1);

namespace Zephyrus\Security;

use InvalidArgumentException;
use Zephyrus\Core\App;
use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;

/**
 * Adds a Content-Security-Policy header to each response that does not already carry a non-blank one.
 * The nonce is new on every request and shared with nonce(): never serve its page from a shared cache.
 * A nonce or a hash makes browsers ignore 'unsafe-inline' in the same directive.
 * Register it after SecureHeadersMiddleware, or leave that one's csp empty: the innermost middleware wins.
 */
final readonly class ContentSecurityPolicyMiddleware implements MiddlewareInterface
{
    private const string NONCE_ATTRIBUTE = 'zephyrus.csp_nonce';

    private const string ANNOUNCED_HEADERS_ATTRIBUTE = 'zephyrus.csp_headers';

    private string $policy;

    private ?ContentSecurityPolicy $nonceTemplate;

    /** @var list<string> */
    private array $nonceDirectives;

    /**
     * @param list<string> $nonceDirectives Directives given the nonce, such as ['script-src']; empty for no nonce.
     *
     * @throws InvalidArgumentException When the policy holds a control character, or a raw string is to take a nonce.
     */
    public function __construct(
        ContentSecurityPolicy|string $policy,
        private bool $reportOnly = false,
        array $nonceDirectives = [],
    ) {
        $this->policy = $policy instanceof ContentSecurityPolicy
            ? $policy->toHeaderValue()
            : trim($policy, SecureHeadersConfig::TRIMMED_CHARACTERS);

        if (!Response::isValidHeaderValue($this->policy)) {
            throw new InvalidArgumentException(sprintf(
                'The %s value contains a control character; write it on one line or build it with ContentSecurityPolicy.',
                $this->headerName(),
            ));
        }

        $this->nonceDirectives = array_values($nonceDirectives);

        if ($this->nonceDirectives !== [] && !$policy instanceof ContentSecurityPolicy) {
            throw new InvalidArgumentException(
                'A nonce requires a ContentSecurityPolicy instance, a raw policy string cannot be extended.',
            );
        }

        $this->nonceTemplate = $policy instanceof ContentSecurityPolicy ? $policy : null;
    }

    /**
     * Whether this middleware can send a non-blank enforced header on a response.
     *
     * @internal Read by KernelBuilder only.
     */
    public function sendsEnforcedPolicy(): bool
    {
        return !$this->reportOnly && ($this->policy !== '' || $this->nonceDirectives !== []);
    }

    /**
     * Whether a middleware outside the caller will write this header on the response.
     *
     * @internal Read by SecureHeadersMiddleware only.
     */
    public static function announcesHeader(Request $request, string $header): bool
    {
        $announced = $request->attribute(self::ANNOUNCED_HEADERS_ATTRIBUTE);

        return is_array($announced) && in_array($header, $announced, true);
    }

    public function process(Request $request, callable $next): Response
    {
        if ($this->nonceTemplate !== null) {
            $this->warnOnUnsafeInline($this->nonceTemplate);
        }

        if ($this->nonceDirectives === [] || $this->nonceTemplate === null) {
            if ($this->policy !== '') {
                $request = $this->announcing($request);
            }

            /** @var Response $response */
            $response = $next($request);

            if ($this->policy === '' || $response->hasNonBlankHeader($this->headerName())) {
                return $response;
            }

            return $response->withHeader($this->headerName(), $this->policy);
        }

        // Minted before the handler, so nonce() in the template matches the header.
        $nonce = $request->attribute(self::NONCE_ATTRIBUTE);
        if (!is_string($nonce)) {
            App::resetNonce();
            $nonce = App::nonce();
            $request = $request->withAttribute(self::NONCE_ATTRIBUTE, $nonce);
        }

        $request = $this->announcing($request);

        $policy = $this->nonceTemplate;
        foreach ($this->nonceDirectives as $directive) {
            $policy = $policy->appendNonce($directive, $nonce);
        }

        /** @var Response $response */
        $response = $next($request);

        $headerValue = $policy->toHeaderValue();
        if ($headerValue === '') {
            return $response;
        }

        if ($response->hasNonBlankHeader($this->headerName())) {
            return $response;
        }

        return $response->withHeader($this->headerName(), $headerValue);
    }

    private function announcing(Request $request): Request
    {
        $announced = $request->attribute(self::ANNOUNCED_HEADERS_ATTRIBUTE);

        return $request->withAttribute(
            self::ANNOUNCED_HEADERS_ATTRIBUTE,
            [...(is_array($announced) ? $announced : []), $this->headerName()],
        );
    }

    private function warnOnUnsafeInline(ContentSecurityPolicy $policy): void
    {
        if (!App::isDebug()) {
            return;
        }

        $nonceDirectives = array_map(
            static fn (string $directive): string => strtolower(trim($directive)),
            $this->nonceDirectives,
        );

        foreach ($policy->toArray() as $name => $values) {
            $directive = (string) $name;
            if (!self::containsUnsafeInline($values)) {
                continue;
            }

            $hasNonce = in_array($directive, $nonceDirectives, true);
            if (!$hasNonce && !self::containsHashSource($values)) {
                continue;
            }

            $message = $hasNonce
                ? "Content-Security-Policy: a nonce was added to %s, which also contains 'unsafe-inline'. "
                    . "Browsers ignore 'unsafe-inline' when a nonce is present, so inline scripts without the "
                    . 'nonce attribute will stop running. Remove one of the two.'
                : "Content-Security-Policy: %s contains a hash and 'unsafe-inline'. "
                    . "Browsers ignore 'unsafe-inline' when a hash is present, so the keyword has no effect "
                    . "today and silently activates the day the hash is removed. Remove one of the two.";

            trigger_error(sprintf($message, $directive), E_USER_WARNING);
        }
    }

    /**
     * @param list<string> $values
     */
    private static function containsUnsafeInline(array $values): bool
    {
        foreach ($values as $value) {
            if (strtolower($value) === "'unsafe-inline'") {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $values
     */
    private static function containsHashSource(array $values): bool
    {
        foreach ($values as $value) {
            if (preg_match("/^'sha(?:256|384|512)-/Di", $value) === 1) {
                return true;
            }
        }

        return false;
    }

    private function headerName(): string
    {
        return $this->reportOnly
            ? 'Content-Security-Policy-Report-Only'
            : 'Content-Security-Policy';
    }
}
