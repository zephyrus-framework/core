<?php

declare(strict_types=1);

namespace Zephyrus\Security;

use Zephyrus\Core\App;
use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;

/**
 * Adds the configured security headers to every response that does not already carry them.
 * A header the route set wins, even a looser one; a blank one does not opt out.
 * A route's Content-Security-Policy replaces the configured one whole: they are not merged.
 * Strict-Transport-Security is sent on HTTPS requests only.
 */
final class SecureHeadersMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly SecureHeadersConfig $config)
    {
    }

    public function config(): SecureHeadersConfig
    {
        return $this->config;
    }

    public function process(Request $request, callable $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        return $this->applyHeaders($request, $response);
    }

    /** Whether the configured csp is set, so it would replace a policy registered outside this middleware. */
    public function hasContentSecurityPolicy(): bool
    {
        return trim($this->config->csp) !== '';
    }

    private function applyHeaders(Request $request, Response $response): Response
    {
        if ($this->config->xFrameOptions !== '') {
            $response = self::withDefault($response, 'X-Frame-Options', $this->config->xFrameOptions);
        }

        if ($this->config->xContentTypeOptions !== '') {
            $response = self::withDefault($response, 'X-Content-Type-Options', $this->config->xContentTypeOptions);
        }

        if ($this->config->referrerPolicy !== '') {
            $response = self::withDefault($response, 'Referrer-Policy', $this->config->referrerPolicy);
        }

        if ($this->config->xssProtection !== '') {
            $response = self::withDefault($response, 'X-XSS-Protection', $this->config->xssProtection);
        }

        if ($this->hasContentSecurityPolicy()) {
            $this->warnWhenReplacingPolicy($request, $response);
            $response = self::withDefault($response, 'Content-Security-Policy', $this->config->csp);
        }

        if ($this->config->permissionsPolicy !== '') {
            $response = self::withDefault($response, 'Permissions-Policy', $this->config->permissionsPolicy);
        }

        $hstsValue = $this->config->hstsHeaderValue();

        if ($hstsValue !== '' && self::isSecure($request)) {
            $response = self::withDefault($response, 'Strict-Transport-Security', $hstsValue);
        }

        return $response;
    }

    private function warnWhenReplacingPolicy(Request $request, Response $response): void
    {
        if ($response->hasNonBlankHeader('Content-Security-Policy')
            || !ContentSecurityPolicyMiddleware::announcesHeader($request, 'Content-Security-Policy')
            || !App::isDebug()
        ) {
            return;
        }

        trigger_error(
            'Content-Security-Policy: the csp of this SecureHeadersMiddleware replaces the policy of this '
            . 'request, because it is registered after (inside) ContentSecurityPolicyMiddleware. Leave its csp '
            . 'empty, or, when both are registered at the same level (global, group or route), register it '
            . 'before ContentSecurityPolicyMiddleware.',
            E_USER_WARNING,
        );
    }

    private static function withDefault(Response $response, string $name, string $value): Response
    {
        return $response->hasNonBlankHeader($name) ? $response : $response->withHeader($name, $value);
    }

    private static function isSecure(Request $request): bool
    {
        return $request->uri()->isSecure();
    }
}
