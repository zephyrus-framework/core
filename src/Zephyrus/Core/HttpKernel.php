<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use Throwable;
use Zephyrus\Core\Config\ConfigurationException;
use Zephyrus\Event\EventDispatcher;
use Zephyrus\Http\BodySize;
use Zephyrus\Http\Error\HttpExceptionResponder;
use Zephyrus\Http\MiddlewarePipeline;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;
use Zephyrus\Routing\RouteDispatcher;
use Zephyrus\Routing\RouteMatch;
use Zephyrus\Security\MaxBodySizeMiddleware;

/**
 * Turns a Request into a Response: routing, global and route middlewares, and error conversion.
 *
 * Route middlewares never post-process the error response of a failing handler.
 * A failing route or handler reaches a global middleware's $next() as a response, not an exception (unless
 * rethrown): transaction handling must check its status before it commits.
 * Global middlewares miss a RequestEvent or ResponseEvent answer, the kernel's own 413 and 400, and the error of a
 * failing global middleware: a header every response needs also belongs at the web server or proxy.
 */
final readonly class HttpKernel
{
    private const string INCOMPLETE_BODY = 'Request body incomplete.';

    private MiddlewarePipeline $globalPipeline;

    private bool $bodyLimitMounted;

    /**
     * @param int|null $configuredMaxBodySize security.maxBodySize, 0 for unlimited; null reports no truncation.
     */
    public function __construct(
        private RouteDispatcher $dispatcher,
        private HttpExceptionResponder $exceptionResponder,
        private ?EventDispatcher $events = null,
        ?MiddlewarePipeline $globalPipeline = null,
        private bool $rethrowUnhandled = false,
        private ?int $configuredMaxBodySize = null,
    ) {
        $this->globalPipeline = $globalPipeline ?? new MiddlewarePipeline();
        $this->bodyLimitMounted = $this->globalPipeline->hasMiddleware(MaxBodySizeMiddleware::class);
    }

    public function handle(Request $request): Response
    {
        if ($this->events !== null) {
            $requestEvent = new RequestEvent($request);
            $this->events->dispatch($requestEvent);

            $shortCircuit = $requestEvent->getResponse();
            if ($shortCircuit !== null) {
                return $this->fireResponseEvent($request, $shortCircuit);
            }
        }

        if ($request->body()->isTruncated()) {
            $this->reportReadLimitBelowConfiguration($request);

            if (!$this->bodyLimitMounted) {
                return $this->fireResponseEvent($request, MaxBodySizeMiddleware::defaultRefusal($request));
            }
        }

        if (self::isIncomplete($request)) {
            return $this->fireResponseEvent($request, self::incompleteBodyRefusal($request));
        }

        try {
            $response = $this->resolveAndPipe($request);
        } catch (KernelRethrowSignal $signal) {
            throw $signal->original;
        }

        return $this->fireResponseEvent($request, $response);
    }

    private function reportReadLimitBelowConfiguration(Request $request): void
    {
        $readLimit = $request->body()->readLimit();
        $configured = $this->configuredMaxBodySize;
        if ($readLimit === null || $configured === null) {
            return;
        }

        if ($configured !== 0 && $configured <= $readLimit) {
            return;
        }

        $override = strtoupper(trim($request->headers()->get('x-http-method-override') ?? ''));
        $sentMethod = $request->method !== 'POST' && $override === $request->method ? 'POST' : $request->method;
        $postMaxSize = BodySize::postMaxSize($sentMethod, $request->headers()->get('content-type'));
        $error = $postMaxSize !== 0 && $readLimit === $postMaxSize
            ? ConfigurationException::postMaxSizeBelowConfiguredLimit($postMaxSize, $configured)
            : ConfigurationException::bodyReadBelowConfiguredLimit($readLimit, $configured);
        $this->fireExceptionEvent($error, $request, ExceptionEvent::SOURCE_REQUEST);

        if ($this->rethrowUnhandled) {
            throw $error;
        }

        // Any client can trigger this on every request: the message alone, never the trace or its paths.
        error_log('Zephyrus: ' . $error->getMessage());
    }

    private static function isIncomplete(Request $request): bool
    {
        $body = $request->body();

        // The malformed guard keeps out a complete multipart POST, whose raw body is empty.
        return $body->readLimit() !== null
            && $body->isMalformed()
            && !$body->isTruncated()
            && BodySize::isIncomplete($request->headers(), $body->raw(), $request->files);
    }

    private static function incompleteBodyRefusal(Request $request): Response
    {
        if (str_contains(strtolower($request->headers()->get('Accept') ?? ''), 'text/html')) {
            return Response::text(self::INCOMPLETE_BODY, 400);
        }

        return Response::json(['error' => self::INCOMPLETE_BODY], 400);
    }

    private function resolveAndPipe(Request $request): Response
    {
        try {
            $match = $this->dispatcher->match($request);
        } catch (Throwable $routingFailure) {
            // Lets a global middleware validating against a resource decline.
            $unmatched = $request->withAttribute(Request::ATTRIBUTE_UNMATCHED_ROUTE, true);

            return $this->pipe(
                $this->globalPipeline,
                $unmatched,
                fn (Request $piped): Response => $this->toErrorResponse(
                    $routingFailure,
                    $piped,
                    ExceptionEvent::SOURCE_ROUTING,
                ),
            );
        }

        return $this->pipe(
            $this->globalPipeline->without($match->route->excludedMiddlewares),
            $request->withMatchedRoute($match),
            fn (Request $piped): Response => $this->dispatchMatchedRoute($match, $piped),
        );
    }

    /**
     * @param callable(Request): Response $destination
     */
    private function pipe(MiddlewarePipeline $pipeline, Request $request, callable $destination): Response
    {
        try {
            return $pipeline->handle($request, $destination);
        } catch (KernelRethrowSignal $signal) {
            // Converting again would call the exception handler twice.
            throw $signal;
        } catch (Throwable $exception) {
            return $this->toErrorResponse($exception, $request, ExceptionEvent::SOURCE_MIDDLEWARE);
        }
    }

    private function dispatchMatchedRoute(RouteMatch $match, Request $request): Response
    {
        try {
            return $this->dispatcher->dispatchMatch($match, $request);
        } catch (Throwable $exception) {
            return $this->toErrorResponse($exception, $request, ExceptionEvent::SOURCE_HANDLER);
        }
    }

    private function toErrorResponse(Throwable $exception, Request $request, string $source): Response
    {
        $this->fireExceptionEvent($exception, $request, $source);

        try {
            $response = $this->exceptionResponder->toMappedResponse($exception, $request);
        } catch (Throwable $responderFailure) {
            // Identity, not instanceof: any other throwable is a failing handler.
            if ($responderFailure !== $exception) {
                $this->fireExceptionEvent($responderFailure, $request, ExceptionEvent::SOURCE_RESPONDER);

                return $this->toHandlerFailureResponse($responderFailure, $exception);
            }

            $response = null;
        }

        return $response ?? $this->toUnhandledResponse($exception, $request);
    }

    private function toUnhandledResponse(Throwable $exception, Request $request): Response
    {
        if ($this->rethrowUnhandled) {
            throw new KernelRethrowSignal($exception);
        }

        $hint = DebugIntegration::refusalHint();
        $reason = $hint === null ? '' : ' (' . $hint . ')';
        self::logError('unhandled exception, answered with a 500' . $reason, $exception);

        return $this->exceptionResponder->internalErrorResponse($request);
    }

    private function toHandlerFailureResponse(Throwable $failure, Throwable $exception): Response
    {
        if ($this->rethrowUnhandled) {
            throw new KernelRethrowSignal($failure);
        }

        self::logError('exception handler failed, answered with a 500', $failure);
        self::logError('exception the failed handler was answering', $exception);

        return Response::text('Internal Server Error', 500);
    }

    private static function logError(string $what, Throwable $exception): void
    {
        try {
            error_log('Zephyrus: ' . $what . ': ' . $exception);
        } catch (Throwable) {
            // A throwing __toString() leaves nothing to report.
        }
    }

    private function fireExceptionEvent(Throwable $exception, Request $request, string $source): void
    {
        if ($this->events === null) {
            return;
        }

        try {
            $this->events->dispatch(
                new ExceptionEvent($request, $exception, $source),
                self::reportListenerFailure(...),
            );
        } catch (Throwable $dispatchFailure) {
            // Nothing thrown here may reach the client.
        }
    }

    private static function reportListenerFailure(Throwable $listenerFailure): void
    {
        try {
            error_log(sprintf(
                'Zephyrus: an ExceptionEvent listener failed and was skipped: %s: %s',
                $listenerFailure::class,
                $listenerFailure->getMessage(),
            ));
        } catch (Throwable) {
            // Nothing left to report to.
        }
    }

    private function fireResponseEvent(Request $request, Response $response): Response
    {
        if ($this->events === null) {
            return $response;
        }

        $responseEvent = new ResponseEvent($request, $response);
        $this->events->dispatch($responseEvent);

        return $responseEvent->getResponse();
    }
}
