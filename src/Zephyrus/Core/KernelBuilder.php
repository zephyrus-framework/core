<?php

declare(strict_types=1);

namespace Zephyrus\Core;

use InvalidArgumentException;
use LogicException;
use Throwable;
use Zephyrus\Container\ContainerInterface;
use Zephyrus\Core\Config\ConfigurationException;
use Zephyrus\Event\EventDispatcher;
use Zephyrus\Http\Error\HttpExceptionResponder;
use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\MiddlewarePipeline;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;
use Zephyrus\Rendering\RenderEngine;
use Zephyrus\Rendering\RenderResponses;
use Zephyrus\Routing\Exception\RouteMiddlewareException;
use Zephyrus\Routing\HandlerResolver;
use Zephyrus\Routing\RouteCollection;
use Zephyrus\Routing\RouteDispatcher;
use Zephyrus\Routing\Router;
use Zephyrus\Security\ContentSecurityPolicyMiddleware;
use Zephyrus\Security\SecureHeadersMiddleware;

/**
 * Fluent builder assembling an HttpKernel without wiring the internal pipeline by hand.
 *
 * Global middlewares wrap error responses too; route middlewares only run for a route that matched.
 */
final class KernelBuilder
{
    private ?Router $router = null;

    /** @var list<MiddlewareInterface> */
    private array $globalMiddlewares = [];

    /** @var array<string, MiddlewareInterface> */
    private array $namedRouteMiddlewares = [];

    /** @var callable(class-string): object|null */
    private mixed $controllerFactory = null;

    private ?EventDispatcher $eventDispatcher = null;

    private ?RenderEngine $renderEngine = null;

    /** @var array<class-string<Throwable>, callable(Throwable, Request): ?Response> */
    private array $exceptionHandlers = [];

    private bool $unhandledExceptionsRethrown = false;

    private ?int $configuredMaxBodySize = null;

    public static function create(): self
    {
        return new self();
    }

    /**
     * Sets the router whose routes are dispatched; without one, every request is answered with 404.
     */
    #[\NoDiscard]
    public function withRouter(Router $router): self
    {
        $clone = clone $this;
        $clone->router = $router;

        return $clone;
    }

    public function router(): ?Router
    {
        return $this->router;
    }

    /** Appends a global middleware; middlewares run in registration order. */
    #[\NoDiscard]
    public function withMiddleware(MiddlewareInterface $middleware): self
    {
        $clone = clone $this;
        $clone->globalMiddlewares[] = $middleware;

        return $clone;
    }

    /** Binds a middleware name that routes can reference; registering the same name again replaces it. */
    public function registerMiddleware(string $name, MiddlewareInterface $middleware): self
    {
        $clone = clone $this;
        $clone->namedRouteMiddlewares[$name] = $middleware;

        return $clone;
    }

    /**
     * Sets the dispatcher of the RequestEvent, ExceptionEvent and ResponseEvent; without one, none fire.
     */
    #[\NoDiscard]
    public function withEventDispatcher(EventDispatcher $dispatcher): self
    {
        $clone = clone $this;
        $clone->eventDispatcher = $dispatcher;

        return $clone;
    }

    /**
     * Replaces the default controller factory (`new $class()`), typically with a DI container resolver.
     *
     * @param callable(class-string): object $factory
     */
    #[\NoDiscard]
    public function withControllerFactory(callable $factory): self
    {
        $clone = clone $this;
        $clone->controllerFactory = $factory;

        return $clone;
    }

    /**
     * Injects the engine into every RenderResponses controller, also one using it through a parent or trait.
     * It replaces an engine the factory set, whatever the order of calls with withControllerFactory().
     */
    #[\NoDiscard]
    public function withRenderEngine(RenderEngine $engine): self
    {
        $clone = clone $this;
        $clone->renderEngine = $engine;

        return $clone;
    }

    /**
     * Resolves controllers through ContainerInterface::get(); it and withControllerFactory() override each other.
     * A singleton binding reuses its controller across requests.
     */
    #[\NoDiscard]
    public function withContainer(ContainerInterface $container): self
    {
        return $this->withControllerFactory(static fn (string $class): object => $container->get($class));
    }

    /**
     * Registers a handler checked before the built-in mappings; the most specific matching class wins.
     * Returning null declines: the built-in mapping applies.
     *
     * @param class-string<Throwable> $exceptionClass
     * @param callable(Throwable, Request): ?Response $handler
     */
    #[\NoDiscard]
    public function withExceptionHandler(string $exceptionClass, callable $handler): self
    {
        $clone = clone $this;
        $clone->exceptionHandlers[$exceptionClass] = $handler;

        return $clone;
    }

    /**
     * Lets an unanswered exception, or one an exception handler throws, leave HttpKernel::handle(), for a debugger.
     * Off by default: it is logged and answered with a 500. ApplicationBuilder::build() may turn it on, never off.
     */
    #[\NoDiscard]
    public function withUnhandledExceptionsRethrown(bool $rethrown = true): self
    {
        $clone = clone $this;
        $clone->unhandledExceptionsRethrown = $rethrown;

        return $clone;
    }

    /**
     * Declares security.maxBodySize (0 for unlimited), so a body Request::fromGlobals() truncated at a smaller read
     * limit is reported as a ConfigurationException.
     *
     * @throws InvalidArgumentException When $bytes is negative.
     */
    #[\NoDiscard]
    public function withConfiguredMaxBodySize(int $bytes): self
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException('Maximum body size must be 0 (unlimited) or a positive byte count.');
        }

        $clone = clone $this;
        $clone->configuredMaxBodySize = $bytes;

        return $clone;
    }

    /**
     * Whether a middleware of the class is registered, globally or under a route name.
     * Matching is by instanceof: a decorator wrapping a framework middleware is not seen.
     *
     * @param class-string $class
     */
    public function hasMiddleware(string $class): bool
    {
        return $this->hasGlobalMiddleware($class) || $this->routeNamesOf($class) !== [];
    }

    /**
     * The route names under which a middleware of the given class is registered.
     *
     * @param class-string $class
     *
     * @return list<string>
     */
    public function routeNamesOf(string $class): array
    {
        $names = [];

        foreach ($this->namedRouteMiddlewares as $name => $middleware) {
            if ($middleware instanceof $class) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * Returns the middlewares registered under a route name, keyed by that name.
     *
     * @return array<int|string, MiddlewareInterface>
     */
    public function namedMiddlewares(): array
    {
        return $this->namedRouteMiddlewares;
    }

    /**
     * Whether a middleware of the class is registered globally; a route-named one does not count.
     *
     * @param class-string $class
     */
    public function hasGlobalMiddleware(string $class): bool
    {
        return $this->globalMiddlewaresOf($class) !== [];
    }

    /**
     * The globally registered middlewares of the given class, in registration order.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    public function globalMiddlewaresOf(string $class): array
    {
        return array_values(array_filter(
            $this->globalMiddlewares,
            static fn (object $middleware): bool => $middleware instanceof $class,
        ));
    }

    /**
     * Assembles a wired HttpKernel; the builder is unchanged and can build again.
     *
     * @throws RouteMiddlewareException When a route names a middleware that is not registered.
     * @throws ConfigurationException When an enforced ContentSecurityPolicyMiddleware is registered
     *   before a SecureHeadersMiddleware that sets a csp. The check covers GLOBAL middlewares only.
     */
    public function build(): HttpKernel
    {
        $this->assertNoShadowedContentSecurityPolicy();

        $routes = ($this->router ?? new Router())->routes();
        $this->assertRouteMiddlewaresAreRegistered($routes);
        $namedMiddlewares = $this->namedRouteMiddlewares;

        $globalPipeline = new MiddlewarePipeline($this->globalMiddlewares);

        $resolver = new HandlerResolver($this->renderEngineAwareFactory());

        $dispatcher = new RouteDispatcher(
            routes: $routes,
            // Global middlewares run in HttpKernel, not here, so they also wrap error responses.
            pipeline: new MiddlewarePipeline(),
            resolver: $resolver->resolve(...),
            routeMiddlewareResolver: $namedMiddlewares !== []
                ? static function (string $name) use ($namedMiddlewares): MiddlewareInterface {
                    return $namedMiddlewares[$name]
                        ?? throw RouteMiddlewareException::unknownMiddleware($name);
                }
                : null,
        );

        $responder = new HttpExceptionResponder();
        foreach ($this->exceptionHandlers as $class => $handler) {
            $responder->registerHandler(
                $class,
                static fn (Throwable $exception, ?Request $request): ?Response => $handler(
                    $exception,
                    $request ?? throw new LogicException('The kernel always passes a request to exception handlers.'),
                ),
            );
        }

        return new HttpKernel(
            $dispatcher,
            $responder,
            $this->eventDispatcher,
            $globalPipeline,
            $this->unhandledExceptionsRethrown,
            $this->configuredMaxBodySize,
        );
    }

    /** @return (callable(class-string): object)|null */
    private function renderEngineAwareFactory(): ?callable
    {
        $engine = $this->renderEngine;

        if ($engine === null) {
            return $this->controllerFactory;
        }

        $factory = $this->controllerFactory ?? static fn (string $class): object => new $class();

        return static function (string $class) use ($factory, $engine): object {
            /** @var class-string $class */
            $controller = $factory($class);

            if (self::usesRenderResponses($controller) && method_exists($controller, 'setRenderEngine')) {
                $controller->setRenderEngine($engine);
            }

            return $controller;
        };
    }

    private static function usesRenderResponses(object $controller): bool
    {
        for ($class = $controller::class; $class !== false; $class = get_parent_class($class)) {
            if (self::traitsUseRenderResponses(class_uses($class) ?: [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $traits
     */
    private static function traitsUseRenderResponses(array $traits): bool
    {
        if (isset($traits[RenderResponses::class])) {
            return true;
        }

        foreach ($traits as $trait) {
            if (self::traitsUseRenderResponses(class_uses($trait) ?: [])) {
                return true;
            }
        }

        return false;
    }

    private function assertRouteMiddlewaresAreRegistered(RouteCollection $routes): void
    {
        $unknown = [];
        foreach ($routes->all() as $route) {
            foreach (array_unique($route->middlewares) as $name) {
                if (!array_key_exists($name, $this->namedRouteMiddlewares)) {
                    $unknown[] = ['name' => $name, 'method' => $route->method, 'path' => $route->path];
                }
            }
        }

        if ($unknown !== []) {
            throw RouteMiddlewareException::unregisteredRouteMiddleware(
                $unknown,
                array_map(strval(...), array_keys($this->namedRouteMiddlewares)),
            );
        }
    }

    /**
     * An enforced policy registered before a csp-setting SecureHeadersMiddleware would never be sent.
     *
     * @throws ConfigurationException
     */
    private function assertNoShadowedContentSecurityPolicy(): void
    {
        $enforcedPolicyOutside = false;

        foreach ($this->globalMiddlewares as $middleware) {
            if ($middleware instanceof ContentSecurityPolicyMiddleware && $middleware->sendsEnforcedPolicy()) {
                $enforcedPolicyOutside = true;

                continue;
            }

            if ($enforcedPolicyOutside && $middleware instanceof SecureHeadersMiddleware && $middleware->hasContentSecurityPolicy()) {
                throw ConfigurationException::shadowedContentSecurityPolicy();
            }
        }
    }
}
