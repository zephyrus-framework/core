<?php

declare(strict_types=1);

namespace Zephyrus\Session;

use Zephyrus\Core\App;
use Zephyrus\Core\Config\SessionConfig;
use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;

/**
 * Starts the session and puts the SessionManager in the request attribute 'session'.
 *
 * As a global middleware it also runs on 404 and 405, so a request that matches no route starts a session.
 * Skip a route with #[WithoutMiddleware]; skip 404 and 405 by wrapping it and testing ATTRIBUTE_UNMATCHED_ROUTE.
 */
final class SessionMiddleware implements MiddlewareInterface
{
    private SessionManager $session;
    private SessionConfig $config;

    /** A new SessionManager is used when none is given. */
    public function __construct(SessionConfig $config, ?SessionManager $session = null)
    {
        $this->config = $config;
        $this->session = $session ?? new SessionManager();
    }

    public function process(Request $request, callable $next): Response
    {
        // A forwarded protocol counts here only when the trusted-proxy allowlist accepts it.
        $this->session->start($this->config, $request->uri()->isSecure());

        App::setSession($this->session);
        $request = $request->withAttribute('session', $this->session);

        return $next($request);
    }

    public function getSessionManager(): SessionManager
    {
        return $this->session;
    }
}
