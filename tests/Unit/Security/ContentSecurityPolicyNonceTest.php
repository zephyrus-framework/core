<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Security;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zephyrus\Core\App;
use Zephyrus\Core\Config\Configuration;
use Zephyrus\Core\Config\ConfigurationException;
use Zephyrus\Core\HttpKernel;
use Zephyrus\Core\KernelBuilder;
use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\MiddlewarePipeline;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;
use Zephyrus\Routing\Router;
use Zephyrus\Security\ContentSecurityPolicy;
use Zephyrus\Security\ContentSecurityPolicyMiddleware;
use Zephyrus\Security\SecureHeadersConfig;
use Zephyrus\Security\SecureHeadersMiddleware;

final class ContentSecurityPolicyNonceTest extends TestCase
{
    private const HASH_SOURCE = "'sha256-47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU='";

    protected function tearDown(): void
    {
        App::reset();
        App::resetNonce();
    }

    private function policy(): ContentSecurityPolicy
    {
        return ContentSecurityPolicy::create()
            ->withDirective('default-src', "'self'")
            ->withDirective('script-src', "'self'")
            ->withDirective('style-src', "'self'");
    }

    private function kernel(ContentSecurityPolicyMiddleware $middleware): \Zephyrus\Core\HttpKernel
    {
        return KernelBuilder::create()
            ->withRouter((new Router())->get('/p', CspNonceController::class . '@ping'))
            ->withMiddleware($middleware)
            ->build();
    }

    public function testDefaultEmitsAByteIdenticalHeaderAndNoNonce(): void
    {
        $expected = "default-src 'self'; script-src 'self'; style-src 'self'";

        $response = $this->kernel(new ContentSecurityPolicyMiddleware($this->policy()))
            ->handle(Request::fromArray('GET', '/p'));

        self::assertSame($expected, $response->headers['content-security-policy']);
        self::assertStringNotContainsString('nonce-', $response->headers['content-security-policy']);
    }

    public function testDefaultStillSupportsRawStringPoliciesAndReportOnly(): void
    {
        $response = $this->kernel(new ContentSecurityPolicyMiddleware("default-src 'none'", reportOnly: true))
            ->handle(Request::fromArray('GET', '/p'));

        self::assertSame("default-src 'none'", $response->headers['content-security-policy-report-only']);
        self::assertArrayNotHasKey('content-security-policy', $response->headers);
    }

    public function testDefaultStillSkipsAnEmptyPolicy(): void
    {
        $response = $this->kernel(new ContentSecurityPolicyMiddleware(''))
            ->handle(Request::fromArray('GET', '/p'));

        self::assertArrayNotHasKey('content-security-policy', $response->headers);
    }

    public function testNonceIsAddedOnlyToTheRequestedDirectives(): void
    {
        $response = $this->kernel(
            new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']),
        )->handle(Request::fromArray('GET', '/p'));

        $header = $response->headers['content-security-policy'];

        self::assertMatchesRegularExpression("/script-src 'self' 'nonce-[A-Za-z0-9+\/=]+'/", $header);
        self::assertStringContainsString("default-src 'self';", $header);
        self::assertStringContainsString("style-src 'self'", $header);
        self::assertSame(1, substr_count($header, 'nonce-'));
    }

    public function testNonceCanBeAddedToSeveralDirectives(): void
    {
        $response = $this->kernel(
            new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src', 'style-src']),
        )->handle(Request::fromArray('GET', '/p'));

        self::assertSame(2, substr_count($response->headers['content-security-policy'], 'nonce-'));
    }

    public function testNonceIsBase64OfSixteenRandomBytes(): void
    {
        $this->kernel(new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']))
            ->handle(Request::fromArray('GET', '/p'));

        $decoded = base64_decode(App::nonce(), true);

        self::assertNotFalse($decoded, 'nonce must be valid base64');
        self::assertSame(16, strlen($decoded), 'nonce must carry 128 bits of entropy');
    }

    public function testTwoResponsesCarryDifferentNonces(): void
    {
        $kernel = $this->kernel(
            new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']),
        );

        $first  = $kernel->handle(Request::fromArray('GET', '/p'))->headers['content-security-policy'];
        $second = $kernel->handle(Request::fromArray('GET', '/p'))->headers['content-security-policy'];

        self::assertNotSame($first, $second, 'a nonce must never be reused across responses');
    }

    public function testNonceReachableFromATemplateMatchesTheHeader(): void
    {
        $response = $this->kernel(
            new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']),
        )->handle(Request::fromArray('GET', '/p'));

        $rendered = $response->body;

        self::assertNotSame('', $rendered);
        self::assertStringContainsString("'nonce-" . $rendered . "'", $response->headers['content-security-policy']);
    }

    public function testTwoNoncedPoliciesInOneRequestNameTheSameNonceAsTheTemplate(): void
    {
        $kernel = KernelBuilder::create()
            ->withRouter((new Router())->get('/p', CspNonceController::class . '@ping'))
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']))
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy(), reportOnly: true, nonceDirectives: ['script-src']))
            ->build();

        $response = $kernel->handle(Request::fromArray('GET', '/p'));
        $source = "'nonce-" . $response->body . "'";

        self::assertStringContainsString($source, $response->headers['content-security-policy']);
        self::assertStringContainsString($source, $response->headers['content-security-policy-report-only']);
    }

    public function testASecondRequestThroughTwoNoncedPoliciesGetsAFreshNonce(): void
    {
        $kernel = KernelBuilder::create()
            ->withRouter((new Router())->get('/p', CspNonceController::class . '@ping'))
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']))
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy(), reportOnly: true, nonceDirectives: ['script-src']))
            ->build();

        $first = $kernel->handle(Request::fromArray('GET', '/p'))->body;
        $second = $kernel->handle(Request::fromArray('GET', '/p'))->body;

        self::assertNotSame($first, $second);
    }

    public function testNonceDoesNotRewriteAPolicyContainingUnsafeInline(): void
    {
        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'"]);

        $response = $this->kernel(new ContentSecurityPolicyMiddleware($policy, nonceDirectives: ['script-src']))
            ->handle(Request::fromArray('GET', '/p'));

        $header = $response->headers['content-security-policy'];

        self::assertStringContainsString("'unsafe-inline'", $header);
        self::assertStringContainsString('nonce-', $header);
    }

    public function testDebugModeWarnsWhenANonceMeetsUnsafeInline(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'"]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(
            new ContentSecurityPolicyMiddleware($policy, nonceDirectives: ['script-src']),
        )->handle(Request::fromArray('GET', '/p')));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('script-src', $warnings[0]);
        self::assertStringContainsString("'unsafe-inline'", $warnings[0]);
    }

    public function testNoWarningWhenDebugIsOff(): void
    {
        App::setConfiguration(Configuration::fromArray(['application' => ['debug' => false]]));

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'"]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(
            new ContentSecurityPolicyMiddleware($policy, nonceDirectives: ['script-src']),
        )->handle(Request::fromArray('GET', '/p')));

        self::assertSame([], $warnings);
    }

    public function testNoWarningWhenTheDirectiveHasNoUnsafeInline(): void
    {
        App::setDebug(true);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(
            new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']),
        )->handle(Request::fromArray('GET', '/p')));

        self::assertSame([], $warnings);
    }

    /**
     * @param callable(): void $run
     * @return list<string>
     */
    private function captureUserWarnings(callable $run): array
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            $run();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }

    public function testDebugModeWarnsWhenAHashMeetsUnsafeInlineWithoutAnyNonce(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'", self::HASH_SOURCE]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('script-src', $warnings[0]);
        self::assertStringContainsString("'unsafe-inline'", $warnings[0]);
        self::assertStringContainsString('hash', $warnings[0]);
    }

    public function testTheNonceWarningNamesTheDirectiveAndTheWayOut(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'"]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(
            new ContentSecurityPolicyMiddleware($policy, nonceDirectives: ['script-src']),
        )->handle(Request::fromArray('GET', '/p')));

        self::assertSame([
            "Content-Security-Policy: a nonce was added to script-src, which also contains 'unsafe-inline'. "
            . "Browsers ignore 'unsafe-inline' when a nonce is present, so inline scripts without the "
            . 'nonce attribute will stop running. Remove one of the two.',
        ], $warnings);
    }

    public function testTheHashWarningNamesTheDirectiveAndTheWayOut(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'", self::HASH_SOURCE]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertSame([
            "Content-Security-Policy: script-src contains a hash and 'unsafe-inline'. "
            . "Browsers ignore 'unsafe-inline' when a hash is present, so the keyword has no effect "
            . 'today and silently activates the day the hash is removed. Remove one of the two.',
        ], $warnings);
    }

    public function testANonceDirectiveWrittenWithPaddingAndCapitalsIsStillMatchedForTheWarning(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'"]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(
            new ContentSecurityPolicyMiddleware($policy, nonceDirectives: [' Script-Src ']),
        )->handle(Request::fromArray('GET', '/p')));

        self::assertSame([
            "Content-Security-Policy: a nonce was added to script-src, which also contains 'unsafe-inline'. "
            . "Browsers ignore 'unsafe-inline' when a nonce is present, so inline scripts without the "
            . 'nonce attribute will stop running. Remove one of the two.',
        ], $warnings);
    }

    public function testTheWarningIsRaisedForADirectiveListedAfterOneWithoutUnsafeInline(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('default-src', ["'self'"])
            ->withDirective('script-src', ["'self'", "'unsafe-inline'", self::HASH_SOURCE]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertSame([
            "Content-Security-Policy: script-src contains a hash and 'unsafe-inline'. "
            . "Browsers ignore 'unsafe-inline' when a hash is present, so the keyword has no effect "
            . 'today and silently activates the day the hash is removed. Remove one of the two.',
        ], $warnings);
    }

    public function testTheWarningIsRaisedAfterAnUnsafeInlineDirectiveThatHasNeitherNonceNorHash(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('style-src', ["'self'", "'unsafe-inline'"])
            ->withDirective('script-src', ["'self'", "'unsafe-inline'", self::HASH_SOURCE]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('script-src', $warnings[0]);
    }

    public function testASourceMerelyContainingAHashPrefixIsNotMistakenForAHash(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'unsafe-inline'", "x'sha256-abc"]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertSame([], $warnings);
    }

    public function testDebugModeWarnsOnceWhenAHashedDirectiveIsAlsoNonced(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'", self::HASH_SOURCE]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(
            new ContentSecurityPolicyMiddleware($policy, nonceDirectives: ['script-src']),
        )->handle(Request::fromArray('GET', '/p')));

        self::assertCount(1, $warnings);
    }

    public function testDebugModeWarnsForAHashedDirectiveWhileAnotherDirectiveIsNonced(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'", self::HASH_SOURCE])
            ->withDirective('style-src', ["'self'"]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(
            new ContentSecurityPolicyMiddleware($policy, nonceDirectives: ['style-src']),
        )->handle(Request::fromArray('GET', '/p')));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('script-src', $warnings[0]);
    }

    public function testDebugModeWarnsForAnUpperCaseHashSource(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'", "'SHA256-47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU='"]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertCount(1, $warnings);
    }

    public function testDebugModeWarnsForAnUpperCaseUnsafeInline(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'UNSAFE-INLINE'", self::HASH_SOURCE]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertCount(1, $warnings);
    }

    public function testDebugModeDoesNotWarnForAHashAloneWithoutUnsafeInline(): void
    {
        App::setDebug(true);

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", self::HASH_SOURCE]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertSame([], $warnings);
    }

    public function testNoHashWarningWhenDebugIsOff(): void
    {
        App::setConfiguration(Configuration::fromArray(['application' => ['debug' => false]]));

        $policy = ContentSecurityPolicy::create()
            ->withDirective('script-src', ["'self'", "'unsafe-inline'", self::HASH_SOURCE]);

        $warnings = $this->captureUserWarnings(fn () => $this->kernel(new ContentSecurityPolicyMiddleware($policy))
            ->handle(Request::fromArray('GET', '/p')));

        self::assertSame([], $warnings);
    }

    public function testRawStringPolicyWithNonceDirectivesIsRejectedAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A nonce requires a ContentSecurityPolicy instance');

        new ContentSecurityPolicyMiddleware("script-src 'self'", nonceDirectives: ['script-src']);
    }

    public function testNoncedPolicySurvivesWhenRegisteredAfterSecureHeaders(): void
    {
        $cspMiddleware = new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']);
        $secureHeaders = new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"]));

        $response = KernelBuilder::create()
            ->withRouter((new Router())->get('/p', CspNonceController::class . '@ping'))
            ->withMiddleware($secureHeaders)
            ->withMiddleware($cspMiddleware)
            ->build()
            ->handle(Request::fromArray('GET', '/p'));

        self::assertStringContainsString('nonce-', $response->headers['content-security-policy']);
    }

    public function testDebugModeWarnsFromAnInnerSecureHeadersThatReplacesTheNoncePolicy(): void
    {
        App::setDebug(true);

        $response = null;
        $warnings = $this->captureUserWarnings(function () use (&$response): void {
            $response = $this->handleOutsideBuilder(
                new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']),
                new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])),
            );
        });

        self::assertSame([
            'Content-Security-Policy: the csp of this SecureHeadersMiddleware replaces the policy of this '
            . 'request, because it is registered after (inside) ContentSecurityPolicyMiddleware. Leave its csp '
            . 'empty, or, when both are registered at the same level (global, group or route), register it '
            . 'before ContentSecurityPolicyMiddleware.',
        ], $warnings);
        self::assertSame("default-src 'none'", $response?->headers['content-security-policy']);
    }

    public function testDebugModeWarnsFromAnInnerSecureHeadersThatReplacesAStaticPolicy(): void
    {
        App::setDebug(true);

        $response = null;
        $warnings = $this->captureUserWarnings(function () use (&$response): void {
            $response = $this->handleOutsideBuilder(
                new ContentSecurityPolicyMiddleware("default-src 'self'"),
                new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])),
            );
        });

        self::assertSame([
            'Content-Security-Policy: the csp of this SecureHeadersMiddleware replaces the policy of this '
            . 'request, because it is registered after (inside) ContentSecurityPolicyMiddleware. Leave its csp '
            . 'empty, or, when both are registered at the same level (global, group or route), register it '
            . 'before ContentSecurityPolicyMiddleware.',
        ], $warnings);
        self::assertSame("default-src 'none'", $response?->headers['content-security-policy']);
    }

    public function testNoWarningFromAnInnerSecureHeadersOverAnEmptyStaticPolicy(): void
    {
        App::setDebug(true);

        $response = null;
        $warnings = $this->captureUserWarnings(function () use (&$response): void {
            $response = $this->handleOutsideBuilder(
                new ContentSecurityPolicyMiddleware(''),
                new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])),
            );
        });

        self::assertSame([], $warnings);
        self::assertSame("default-src 'none'", $response?->headers['content-security-policy']);
    }

    public function testNoWarningFromAnInnerSecureHeadersOverAStaticPolicyWhenDebugIsOff(): void
    {
        $warnings = $this->captureUserWarnings(function (): void {
            $this->handleOutsideBuilder(
                new ContentSecurityPolicyMiddleware("default-src 'self'"),
                new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])),
            );
        });

        self::assertSame([], $warnings);
    }

    public function testNoWarningWhenARouteSetsItsOwnPolicyUnderANoncedMiddleware(): void
    {
        App::setDebug(true);

        $response = null;
        $warnings = $this->captureUserWarnings(function () use (&$response): void {
            $response = (new MiddlewarePipeline([
                new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']),
            ]))->handle(
                Request::fromArray('GET', '/p'),
                static fn (Request $request): Response => Response::text('ok')
                    ->withHeader('Content-Security-Policy', "default-src 'none'"),
            );
        });

        self::assertSame([], $warnings);
        self::assertSame("default-src 'none'", $response?->headers['content-security-policy']);
    }

    public function testNoWarningWhenTheNoncedMiddlewareIsReportOnly(): void
    {
        App::setDebug(true);

        $response = null;
        $warnings = $this->captureUserWarnings(function () use (&$response): void {
            $response = $this->handleOutsideBuilder(
                new ContentSecurityPolicyMiddleware($this->policy(), reportOnly: true, nonceDirectives: ['script-src']),
                new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])),
            );
        });

        self::assertSame([], $warnings);
        self::assertSame("default-src 'none'", $response?->headers['content-security-policy']);
        self::assertStringContainsString('nonce-', $response?->headers['content-security-policy-report-only']);
    }

    public function testNoNonceWarningWhenTheNoncePolicyIsAppliedInDebugMode(): void
    {
        App::setDebug(true);

        $warnings = $this->captureUserWarnings(fn () => KernelBuilder::create()
            ->withRouter((new Router())->get('/p', CspNonceController::class . '@ping'))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])))
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']))
            ->build()
            ->handle(Request::fromArray('GET', '/p')));

        self::assertSame([], $warnings);
    }

    public function testNoNonceWarningWhenTheNoncePolicyIsNotAppliedAndDebugIsOff(): void
    {
        App::setConfiguration(Configuration::fromArray(['application' => ['debug' => false]]));

        $warnings = $this->captureUserWarnings(fn () => $this->handleOutsideBuilder(
            new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']),
            new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])),
        ));

        self::assertSame([], $warnings);
    }

    /** KernelBuilder refuses this order: the runtime warning covers stacks it cannot inspect. */
    private function handleOutsideBuilder(MiddlewareInterface $outer, MiddlewareInterface $inner): Response
    {
        return (new MiddlewarePipeline([$outer, $inner]))->handle(
            Request::fromArray('GET', '/p'),
            static fn (Request $request): Response => Response::text(nonce()),
        );
    }

    public function testBuildRefusesNoncedPolicyRegisteredBeforeSecureHeadersWithACsp(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('ContentSecurityPolicyMiddleware');
        $this->expectExceptionMessage('SecureHeadersMiddleware');

        KernelBuilder::create()
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy(), nonceDirectives: ['script-src']))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])))
            ->build();
    }

    public function testBuildRefusesPlainPolicyRegisteredBeforeSecureHeadersWithACsp(): void
    {
        $this->expectException(ConfigurationException::class);

        KernelBuilder::create()
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy()))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])))
            ->build();
    }

    public function testBuildAcceptsPolicyRegisteredBeforeSecureHeadersWithoutACsp(): void
    {
        $kernel = KernelBuilder::create()
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy()))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray([])))
            ->build();

        self::assertInstanceOf(HttpKernel::class, $kernel);
    }

    /** @return iterable<string, array{string}> */
    public static function blankPolicies(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => [" \t\n "];
    }

    #[DataProvider('blankPolicies')]
    public function testBuildAcceptsBlankPolicyRegisteredBeforeSecureHeadersWithACsp(string $blank): void
    {
        $kernel = KernelBuilder::create()
            ->withMiddleware(new ContentSecurityPolicyMiddleware($blank))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])))
            ->build();

        self::assertInstanceOf(HttpKernel::class, $kernel);
    }

    public function testBuildAcceptsEmptyObjectPolicyRegisteredBeforeSecureHeadersWithACsp(): void
    {
        $kernel = KernelBuilder::create()
            ->withMiddleware(new ContentSecurityPolicyMiddleware(ContentSecurityPolicy::create()))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])))
            ->build();

        self::assertInstanceOf(HttpKernel::class, $kernel);
    }

    public function testBuildRefusesEmptyPolicyWithANonceRegisteredBeforeSecureHeadersWithACsp(): void
    {
        $this->expectException(ConfigurationException::class);

        KernelBuilder::create()
            ->withMiddleware(new ContentSecurityPolicyMiddleware(ContentSecurityPolicy::create(), nonceDirectives: ['script-src']))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])))
            ->build();
    }

    public function testBuildAcceptsBlankCspOnSecureHeadersAsNotConfigured(): void
    {
        $kernel = KernelBuilder::create()
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy()))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => " \t "])))
            ->build();

        self::assertInstanceOf(HttpKernel::class, $kernel);
    }

    public function testBuildAcceptsReportOnlyPolicyRegisteredBeforeSecureHeadersWithACsp(): void
    {
        $kernel = KernelBuilder::create()
            ->withMiddleware(new ContentSecurityPolicyMiddleware($this->policy(), reportOnly: true))
            ->withMiddleware(new SecureHeadersMiddleware(SecureHeadersConfig::fromArray(['csp' => "default-src 'none'"])))
            ->build();

        self::assertInstanceOf(HttpKernel::class, $kernel);
    }
}

final class CspNonceController
{
    public function ping(): Response
    {
        return Response::text(nonce());
    }
}
