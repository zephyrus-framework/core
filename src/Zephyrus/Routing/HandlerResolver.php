<?php

declare(strict_types=1);

namespace Zephyrus\Routing;

use Closure;
use ReflectionException;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Throwable;
use Zephyrus\Controller\ControllerLifecycleInterface;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;
use Zephyrus\Routing\Exception\HandlerResolverException;
use Zephyrus\Routing\Exception\RouteParameterException;

/**
 * Invokes a "ClassName@method" route handler, resolving its parameters, and returns its Response.
 *
 * A parameter named like a route placeholder never takes a request attribute, so middleware cannot replace it.
 * Without a factory, controllers are instantiated with no constructor arguments.
 */
final class HandlerResolver
{
    /**
     * @var Closure(class-string): object
     */
    private Closure $factory;

    /**
     * @param callable(class-string): object|null $factory
     */
    public function __construct(?callable $factory = null)
    {
        $this->factory = $factory !== null
            ? Closure::fromCallable($factory)
            : static fn (string $class): object => new $class();
    }

    /**
     * Resolves and invokes the handler.
     *
     * @throws HandlerResolverException When the handler, class, method or a parameter cannot be resolved.
     * @throws RouteParameterException When a route or request attribute value cannot be cast to its parameter type.
     */
    public function resolve(RouteMatch $match, Request $request): Response
    {
        [$class, $method] = $this->parseHandler($match->route->handler);

        if (!class_exists($class) && !interface_exists($class)) {
            throw HandlerResolverException::missingClass($class);
        }

        try {
            $controller = ($this->factory)($class);
        } catch (Throwable $e) {
            throw HandlerResolverException::unresolvableClass($class, $e);
        }

        if ($controller instanceof ControllerLifecycleInterface) {
            $early = $controller->before($request);

            if ($early !== null) {
                return $early;
            }
        }

        $response = $this->invoke($controller, $class, $method, $request, $match);

        if ($controller instanceof ControllerLifecycleInterface) {
            $response = $controller->after($request, $response);
        }

        return $response;
    }

    /** @return array{string, string} */
    private function parseHandler(string $handler): array
    {
        if (!str_contains($handler, '@')) {
            throw HandlerResolverException::invalidHandlerFormat($handler);
        }

        [$class, $method] = explode('@', $handler, 2);

        if ($class === '' || $method === '') {
            throw HandlerResolverException::invalidHandlerFormat($handler);
        }

        return [$class, $method];
    }

    private function invoke(
        object $controller,
        string $class,
        string $method,
        Request $request,
        RouteMatch $match,
    ): Response {
        try {
            $reflection = new ReflectionMethod($controller, $method);
        } catch (ReflectionException $e) {
            throw HandlerResolverException::unresolvableMethod($class, $method, $e);
        }

        $args = [];

        $positionalPool = $this->resolvePositionalPool($match, $request);
        $routeParameterNames = $this->routeParameterNames($match->route->path);

        foreach ($reflection->getParameters() as $param) {
            $type = $param->getType();
            $name = $param->getName();

            if ($this->acceptsRequestType($type)) {
                $args[] = $request;
                continue;
            }

            // A route placeholder is always read from the match: an attribute must never replace a constrained segment.
            if (in_array($name, $routeParameterNames, true) && array_key_exists($name, $match->parameters)) {
                $args[] = $this->castToType($match->parameters[$name], $type, $class, $method, $name);
                unset($positionalPool[$name]);
                continue;
            }

            if (array_key_exists($name, $request->attributes)) {
                $attrValue = $request->attributes[$name];
                $args[] = $this->castToType($attrValue, $type, $class, $method, $name);
                unset($positionalPool[$name]);
                continue;
            }

            if ($positionalPool !== []) {
                $attrValue = array_shift($positionalPool);
                $args[] = $this->castToType($attrValue, $type, $class, $method, $name);
                continue;
            }

            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            throw HandlerResolverException::unresolvedParameter($class, $method, $name);
        }

        return $reflection->invoke($reflection->isStatic() ? null : $controller, ...$args);
    }

    /**
     * Only this route's placeholders: other middleware attributes would shift later parameters off their defaults.
     *
     * @return array<string, mixed>
     */
    private function resolvePositionalPool(RouteMatch $match, Request $request): array
    {
        $pool = [];

        foreach ($this->routeParameterNames($match->route->path) as $name) {
            if (array_key_exists($name, $match->parameters)) {
                $pool[$name] = $match->parameters[$name];
                continue;
            }

            if (array_key_exists($name, $request->attributes)) {
                $pool[$name] = $request->attributes[$name];
            }
        }

        return $pool;
    }

    /** @return array<int, string> */
    private function routeParameterNames(string $path): array
    {
        $names = [];

        foreach (explode('/', trim($path, '/')) as $segment) {
            if (strlen($segment) > 2 && str_starts_with($segment, '{') && str_ends_with($segment, '}')) {
                $names[] = substr($segment, 1, -1);
            }
        }

        return $names;
    }

    private function acceptsRequestType(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName() === Request::class;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $candidate) {
                if ($candidate instanceof ReflectionNamedType && $candidate->getName() === Request::class) {
                    return true;
                }
            }
        }

        return false;
    }

    private function castToType(
        mixed $value,
        ?ReflectionType $type,
        string $class,
        string $method,
        string $parameter,
    ): mixed {
        if ($type === null) {
            return $value;
        }

        if ($type instanceof ReflectionUnionType) {
            // DNF members may be intersections, which have no coercion rule: only named members are cast.
            $hasCompositeMember = false;

            foreach ($type->getTypes() as $candidate) {
                if (!$candidate instanceof ReflectionNamedType) {
                    $hasCompositeMember = true;
                    continue;
                }

                $cast = $this->tryCastToNamedType($value, $candidate);
                if ($cast !== self::uncastable()) {
                    return $cast;
                }
            }

            // An intersection member may accept the untouched value, so it is not rejected here.
            if ($hasCompositeMember) {
                return $value;
            }

            throw new RouteParameterException(
                $class,
                $method,
                $parameter,
                $this->describeType($type),
                $value,
            );
        }

        // Intersections get no coercion (PHP enforces them at invoke()) and are never nullable.
        if (!$type instanceof ReflectionNamedType) {
            if ($value === null) {
                throw new RouteParameterException(
                    $class,
                    $method,
                    $parameter,
                    $this->describeType($type),
                    $value,
                );
            }

            return $value;
        }

        return $this->castToNamedType($value, $type, $class, $method, $parameter);
    }

    private function castToNamedType(
        mixed $value,
        ReflectionNamedType $type,
        string $class,
        string $method,
        string $parameter,
    ): mixed {
        $cast = $this->tryCastToNamedType($value, $type);
        if ($cast === self::uncastable()) {
            throw new RouteParameterException($class, $method, $parameter, $type->getName(), $value);
        }

        return $cast;
    }

    private function tryCastToNamedType(mixed $value, ReflectionNamedType $type): mixed
    {
        if ($value === null) {
            return $type->allowsNull() ? null : self::uncastable();
        }

        return match ($type->getName()) {
            'int' => $this->tryInt($value),
            'float' => $this->tryFloat($value),
            'bool' => $this->tryBool($value),
            'string' => $this->tryString($value),
            default => $value,
        };
    }

    private static function uncastable(): object
    {
        static $marker = new \stdClass();

        return $marker;
    }

    /** (int) saturates silently, so the digits must survive a round trip. */
    private function tryInt(mixed $value): int|object
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            $negative = str_starts_with($value, '-');
            $digits = ltrim($negative ? substr($value, 1) : $value, '0');
            if ($digits === '') {
                $digits = '0';
            }

            $canonical = ($negative && $digits !== '0' ? '-' : '') . $digits;
            $converted = (int) $value;

            if ((string) $converted === $canonical) {
                return $converted;
            }
        }

        return self::uncastable();
    }

    private function tryFloat(mixed $value): float|object
    {
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return self::uncastable();
    }

    private function tryBool(mixed $value): bool|object
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }

        if (is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return self::uncastable();
    }

    private function tryString(mixed $value): string|object
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        return self::uncastable();
    }

    private function describeType(ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName();
        }

        if ($type instanceof ReflectionUnionType) {
            return implode('|', array_map($this->describeType(...), $type->getTypes()));
        }

        if ($type instanceof ReflectionIntersectionType) {
            return implode('&', array_map($this->describeType(...), $type->getTypes()));
        }

        return 'mixed';
    }
}
