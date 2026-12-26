<?php

declare(strict_types=1);

/** Example entry point, the only PHP file the web server exposes: rewrite every non-file request here. */

require dirname(__DIR__) . '/vendor/autoload.php';

use Zephyrus\Controller\Controller;
use Zephyrus\Core\KernelBuilder;
use Zephyrus\Http\MiddlewareInterface;
use Zephyrus\Http\Request;
use Zephyrus\Http\Response;
use Zephyrus\Localization\JsonLocaleLoader;
use Zephyrus\Localization\Translator;
use Zephyrus\Routing\Attribute\Route;
use Zephyrus\Routing\Router;

/**
 * Responds to GET /health with a JSON liveness probe.
 */
final class HealthController extends Controller
{
    public function __construct(private readonly Translator $translator)
    {
    }

    #[Route('/health', 'GET', name: 'health')]
    public function show(Request $request): Response
    {
        return $this->json([
            'status' => 'ok',
            'framework' => 'zephyrus2',
            'message' => $this->translator->trans('health.message', locale: (string) $request->attribute('locale', 'en')),
        ]);
    }
}

/** Example user resource: route constraints, named routes, parameter injection and redirect-after-POST. */
final class UserController extends Controller
{
    public function __construct(private readonly Translator $translator)
    {
    }

    public function before(Request $request): ?Response
    {
        if ($request->headers()->get('X-Api-Key') === null) {
            return $this->respond(['error' => 'API key required'], 401);
        }

        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        return $response->withHeader('X-Frame-Options', 'DENY');
    }

    #[Route('/users', 'GET', name: 'users.index')]
    public function index(): Response
    {
        return $this->json([
            'users' => [
                ['id' => 1, 'name' => 'Alice'],
                ['id' => 2, 'name' => 'Bob'],
            ],
        ]);
    }

    #[Route('/users/{id}', 'GET', constraints: ['id' => '\d+'], name: 'users.show')]
    public function show(int $id): Response
    {
        return $this->json(['id' => $id, 'name' => 'Alice']);
    }

    #[Route('/users', 'POST', name: 'users.store')]
    public function store(Request $request): Response
    {
        $name = (string) ($request->body()->get('name') ?? 'Anonymous');

        // Stands in for the ID of a database insert.
        $newId = 42;
        return Response::redirect('/users/' . $newId, 303)
            ->withHeader('X-Frame-Options', 'DENY');
    }
}

/** Public read-only resource, without lifecycle hooks. */
final class ArticleController extends Controller
{
    public function __construct(private readonly Translator $translator)
    {
    }

    #[Route('/articles', 'GET', name: 'articles.index')]
    public function index(): Response
    {
        return $this->json(['articles' => []]);
    }

    #[Route('/articles/{slug}', 'GET', name: 'articles.show')]
    public function show(string $slug): Response
    {
        return $this->json(['slug' => $slug]);
    }
}

/** Stamps every response with a unique X-Request-Id header for correlation. */
final class RequestIdMiddleware implements MiddlewareInterface
{
    public function process(Request $request, callable $next): Response
    {
        $response = $next($request);

        return $response->withHeader('X-Request-Id', bin2hex(random_bytes(8)));
    }
}

final class LocaleMiddleware implements MiddlewareInterface
{
    public function process(Request $request, callable $next): Response
    {
        $header = $request->headers()->get('Accept-Language', '');
        $locale = str_starts_with(strtolower($header), 'fr') ? 'fr' : 'en';

        return $next($request->withAttribute('locale', $locale));
    }
}

$router = (new Router())
    ->controller(HealthController::class)
    ->controller(UserController::class)
    ->controller(ArticleController::class);

$translator = new Translator(
    new JsonLocaleLoader(dirname(__DIR__) . '/resources/lang'),
    'en'
);

$kernel = KernelBuilder::create()
    ->withRouter($router)
    ->withMiddleware(new RequestIdMiddleware())
    ->withMiddleware(new LocaleMiddleware())
    ->withControllerFactory(static fn (string $class): object => new $class($translator))
    ->build();

$request  = Request::fromGlobals();
$response = $kernel->handle($request);
$response->send();
