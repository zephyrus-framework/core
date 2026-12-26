<?php

declare(strict_types=1);

namespace Zephyrus\Security;

use Closure;
use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;

use function preg_match;
use function str_contains;
use function strtolower;

/**
 * Refuses with a 403 a state-changing request that carries no valid synchronizer token.
 * GET, HEAD, OPTIONS and TRACE are never checked: keep them free of side effects.
 * The token is read from the configured body field, or from the header when that field is absent.
 * Register MaxBodySizeMiddleware before it: a body too large reads as empty, so its form token is missing.
 */
final class CsrfMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    private const FORM_REFUSAL = 'This form could not be verified. Your session may have expired or not been saved. '
        . 'Reload the page and try again.';

    /**
     * $onFailure answers a request that may be forged: never replay it or act on the account.
     *
     * @param CsrfConfig $config From CsrfConfig::fromSecurityConfig(): a bare one ignores security.csrf.exceptions.
     * @param (Closure(Request, CsrfFailure): ?Response)|null $onFailure Returning null keeps the default 403.
     */
    public function __construct(
        private readonly CsrfTokenManagerInterface $tokenManager,
        private readonly CsrfConfig $config = new CsrfConfig(),
        private readonly ?Closure $onFailure = null,
    ) {
    }

    public function config(): CsrfConfig
    {
        return $this->config;
    }

    public function process(Request $request, callable $next): Response
    {
        if ($this->config->enabled
            && !$this->isUnmatchedRoute($request)
            && !in_array($request->method, self::SAFE_METHODS, true)
            && !$this->isPathExcluded($request)
        ) {
            $failure = $this->tokenFailure($request);

            if ($failure !== null) {
                return $this->refuse($request, $failure);
            }
        }

        return $next($request);
    }

    private function refuse(Request $request, CsrfFailure $failure): Response
    {
        if ($this->onFailure !== null) {
            $response = ($this->onFailure)($request, $failure);

            if ($response !== null) {
                return $response;
            }
        }

        if (str_contains(strtolower($request->headers()->get('Accept') ?? ''), 'text/html')) {
            return Response::text(self::FORM_REFUSAL, 403);
        }

        return Response::json(
            ['error' => 'Invalid or missing CSRF token.'],
            403,
        );
    }

    /** No handler runs on an unmatched route, so its 404 or 405 is answered instead of a refusal. */
    private function isUnmatchedRoute(Request $request): bool
    {
        return $request->attribute(Request::ATTRIBUTE_UNMATCHED_ROUTE) === true;
    }

    private function isPathExcluded(Request $request): bool
    {
        // Match the canonical path the router dispatches, never the raw URI path.
        $path = $request->path();
        foreach ($this->config->excludedPathPatterns as $pattern) {
            if (@preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    private function tokenFailure(Request $request): ?CsrfFailure
    {
        $submitted = $request->body()->get($this->config->bodyField)
            ?? $request->headers()->get($this->config->headerName);

        if ($submitted === null || !is_string($submitted) || $submitted === '') {
            return CsrfFailure::TokenMissing;
        }

        return $this->tokenManager->isTokenValid($submitted) ? null : CsrfFailure::TokenInvalid;
    }
}
