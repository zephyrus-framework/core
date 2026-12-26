<?php

declare(strict_types=1);

namespace Zephyrus\Security;

use Closure;
use InvalidArgumentException;
use Zephyrus\Http\BodySize;
use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;

use function max;
use function min;
use function str_contains;
use function strtolower;

/**
 * Refuses with a 413 a request whose body exceeds a byte budget.
 * Measures the largest of the Content-Length, the raw body, and the files plus, without a raw body, the fields.
 * A body that Request::fromGlobals() truncated is refused whatever this budget: give both the same limit.
 * Register it before CsrfMiddleware: a body too large reads as empty, so its form token is missing.
 * A budget, not a defence: set the web server's body limit and post_max_size too.
 */
final class MaxBodySizeMiddleware implements MiddlewareInterface
{
    private const string DEFAULT_MESSAGE = 'Request body too large.';

    /**
     * $onFailure receives input an attacker controls: never replay the request or act on the account.
     *
     * @param int $maxBytes 0 means unlimited.
     * @param string $message Sent verbatim, as plain text or JSON: write it in your users' language.
     * @param (Closure(Request, BodyTooLarge): ?Response)|null $onFailure Returning null keeps the default 413.
     * @throws InvalidArgumentException When $maxBytes is negative.
     */
    public function __construct(
        private readonly int $maxBytes,
        private readonly string $message = self::DEFAULT_MESSAGE,
        private readonly ?Closure $onFailure = null,
    ) {
        if ($maxBytes < 0) {
            throw new InvalidArgumentException('Maximum body size must be 0 (unlimited) or a positive byte count.');
        }
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    public function process(Request $request, callable $next): Response
    {
        if ($request->body()->isTruncated()) {
            return $this->refuse($request, $this->truncatedBodyRefusal($request));
        }

        if ($this->maxBytes === 0) {
            /** @var Response */
            return $next($request);
        }

        $bytes = self::bodyBytes($request);

        if ($bytes > $this->maxBytes) {
            return $this->refuse($request, new BodyTooLarge($bytes, $this->maxBytes));
        }

        /** @var Response */
        return $next($request);
    }

    private function truncatedBodyRefusal(Request $request): BodyTooLarge
    {
        $readLimit = $request->body()->readLimit() ?? 0;
        $limit = match (true) {
            $this->maxBytes === 0 => $readLimit,
            $readLimit === 0      => $this->maxBytes,
            default               => min($this->maxBytes, $readLimit),
        };

        return new BodyTooLarge(
            max(self::bodyBytes($request), self::pastLimit($limit), self::pastLimit($readLimit)),
            $limit,
        );
    }

    private static function pastLimit(int $limit): int
    {
        return $limit < PHP_INT_MAX ? $limit + 1 : $limit;
    }

    private function refuse(Request $request, BodyTooLarge $refusal): Response
    {
        if ($this->onFailure !== null) {
            $response = ($this->onFailure)($request, $refusal);

            if ($response !== null) {
                return $response;
            }
        }

        return self::defaultRefusal($request, $this->message);
    }

    /**
     * Returns the default 413: text/plain when Accept lists text/html, JSON {"error": ...} otherwise.
     *
     * @internal Shared with HttpKernel.
     */
    public static function defaultRefusal(Request $request, string $message = self::DEFAULT_MESSAGE): Response
    {
        if (str_contains(strtolower($request->headers()->get('Accept') ?? ''), 'text/html')) {
            return Response::text($message, 413);
        }

        return Response::json(['error' => $message], 413);
    }

    private static function bodyBytes(Request $request): int
    {
        return BodySize::measure(
            $request->headers()->get('content-length'),
            $request->body()->raw(),
            $request->body()->all(),
            $request->files,
        );
    }
}
