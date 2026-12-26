<?php

declare(strict_types=1);

namespace Zephyrus\Security;

use Zephyrus\Http\Request;

/**
 * Authorises a request when a named attribute holds one of the allowed values, compared strictly.
 * A name the route takes from the URL is always refused, even when a middleware later overwrote its value.
 */
final class RequestAttributeGuard implements AuthGuardInterface
{
    /**
     * @param list<scalar|null> $allowedValues
     */
    public function __construct(
        private readonly string $attribute,
        private readonly array $allowedValues,
    ) {
    }

    public function isAuthorized(Request $request): bool
    {
        if ($request->isRouteParameter($this->attribute)) {
            return false;
        }

        $value = $request->attribute($this->attribute);

        if (is_array($value) || is_object($value)) {
            return false;
        }

        return in_array($value, $this->allowedValues, true);
    }
}
