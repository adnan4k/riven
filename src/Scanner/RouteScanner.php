<?php

namespace Riven\Scanner;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Routing\ViewController;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;
use Throwable;

class RouteScanner
{
    /**
     * URIs registered by the framework or common packages.
     */
    public const DEFAULT_EXCLUDED_URIS = [
        'up',
        '_ignition/*',
        'sanctum/*',
        'storage/*',
    ];

    /**
     * Framework controllers that back app-defined routes (Route::view, Route::redirect),
     * so living under vendor/ doesn't make them vendor routes.
     */
    private const APP_ROUTE_CONTROLLERS = [
        ViewController::class,
        RedirectController::class,
    ];

    private ?string $vendorPath;

    /** @var array<int, array{route_id: string, code: string, message: string}> */
    private array $warnings = [];

    /**
     * @param  string[]  $excludedUris  Wildcard patterns matched with Str::is()
     * @param  ?string  $vendorPath  Routes whose action is defined under this path are skipped
     * @param  string[]  $includedUris  If non-empty, only URIs matching one of these are kept
     */
    public function __construct(
        private Router $router,
        private array $excludedUris = self::DEFAULT_EXCLUDED_URIS,
        ?string $vendorPath = null,
        private ActionReflector $actions = new ActionReflector,
        private RulesExtractor $rules = new RulesExtractor,
        private ResourceDetector $resources = new ResourceDetector,
        private array $includedUris = [],
        private InlineRulesDetector $inline = new InlineRulesDetector,
    ) {
        // Reflection reports resolved paths, so compare against a resolved path too.
        $this->vendorPath = $vendorPath === null ? null : (realpath($vendorPath) ?: $vendorPath);
    }

    /**
     * @return array{routes: array<int, array<string, mixed>>, warnings: array<int, array{route_id: string, code: string, message: string}>}
     */
    public function scan(): array
    {
        $this->warnings = [];

        $routes = collect($this->scannedRoutes())
            ->map(fn (Route $route) => $this->describe($route))
            ->values()
            ->all();

        return ['routes' => $routes, 'warnings' => $this->warnings];
    }

    /**
     * The rules for a route as written: strings and rule objects, for callers
     * that build values from them (riven:fake-body). From the FormRequest, else
     * from inline validation; null when the route has neither.
     *
     * @return ?array{source: string, form_request: ?string, rules: array<string, list<mixed>>}
     *
     * @throws Throwable when a FormRequest's rules() needs a live request
     */
    public function rawRules(string $id): ?array
    {
        $route = collect($this->scannedRoutes())->first(fn (Route $route) => $this->id($route) === $id);
        if ($route === null) {
            return null;
        }

        if ($formRequest = $this->formRequest($route)) {
            return ['source' => 'form_request', 'form_request' => $formRequest, 'rules' => $this->rules->raw($formRequest)];
        }

        $inline = $this->inline->detect($route);
        if ($inline === null || ($inline['rules'] === [] && $inline['dynamic'])) {
            return null;
        }

        return ['source' => 'inline', 'form_request' => null, 'rules' => $inline['rules']];
    }

    /**
     * @return list<Route>
     */
    private function scannedRoutes(): array
    {
        return array_values(array_filter(
            $this->router->getRoutes()->getRoutes(),
            fn (Route $route) => $this->isIncludedUri($route)
                && ! $this->isExcludedUri($route)
                && ! $this->isVendorAction($route)
                && ! $this->isRivenDashboard($route),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Route $route): array
    {
        $id = $this->id($route);

        return [
            'id' => $id,
            'uri' => $route->uri(),
            'methods' => $route->methods(),
            'name' => $route->getName(),
            'domain' => $route->getDomain(),
            'action' => $this->action($route),
            ...$this->middleware($route, $id),
            'parameters' => $this->parameters($route),
            'request' => $this->request($route, $id),
            'response' => $this->resources->detect($route),
        ];
    }

    /**
     * One id per route: the first non-HEAD method plus the URI, e.g. "GET /users".
     */
    private function id(Route $route): string
    {
        $methods = array_values(array_diff($route->methods(), ['HEAD']));
        $method = $methods[0] ?? $route->methods()[0];

        return $method.' /'.ltrim($route->uri(), '/');
    }

    /**
     * @return array{type: string, class: ?string, method: ?string}
     */
    private function action(Route $route): array
    {
        // getActionName() is 'Closure' for both live and cached (serialized) closures.
        if ($route->getActionName() === 'Closure') {
            return ['type' => 'closure', 'class' => null, 'method' => null];
        }

        // 'uses' is normalized to Class@method (invokables get @__invoke); getActionMethod()
        // reads the un-normalized name instead and returns the class for invokables.
        [, $method] = Str::parseCallback($route->getAction('uses'));

        return [
            'type' => $method === '__invoke' ? 'invokable' : 'controller',
            'class' => ltrim($route->getControllerClass(), '\\'),
            'method' => $method,
        ];
    }

    /**
     * Declared names (aliases, groups, controller middleware) and the classes they resolve to.
     *
     * @return array{middleware: string[], middleware_resolved: string[]}
     */
    private function middleware(Route $route, string $id): array
    {
        try {
            // Includes controller middleware; for controllers using the legacy
            // getMiddleware() style this instantiates the controller.
            $declared = $route->gatherMiddleware();
            $excluded = $route->excludedMiddleware();
        } catch (Throwable $e) {
            $declared = $route->middleware();
            $excluded = (array) $route->getAction('excluded_middleware');

            $this->warnings[] = [
                'route_id' => $id,
                'code' => 'controller_middleware_unresolved',
                'message' => 'Could not instantiate the controller to read its middleware: '.$e->getMessage(),
            ];
        }

        return [
            'middleware' => array_values($declared),
            'middleware_resolved' => array_values($this->router->resolveMiddleware($declared, $excluded)),
        ];
    }

    /**
     * @return array<int, array{name: string, required: bool, pattern: ?string}>
     */
    private function parameters(Route $route): array
    {
        $path = $route->getDomain().'/'.$route->uri();

        return array_map(fn (string $name) => [
            'name' => $name,
            'required' => ! str_contains($path, '{'.$name.'?}'),
            'pattern' => $route->wheres[$name] ?? null,
        ], $route->parameterNames());
    }

    /**
     * Rules come from the FormRequest; without one, from validation written
     * inline in the action ($request->validate([...]) and friends).
     *
     * @return array{form_request: ?string, rules: ?array<string, string[]>, rules_source: ?string}
     */
    private function request(Route $route, string $id): array
    {
        $formRequest = $this->formRequest($route);
        if ($formRequest !== null) {
            return ['form_request' => $formRequest, 'rules' => $this->rulesFor($formRequest, $id), 'rules_source' => 'form_request'];
        }

        $inline = $this->inline->detect($route);
        if ($inline === null) {
            return ['form_request' => null, 'rules' => null, 'rules_source' => null];
        }

        $where = $route->getActionName();
        if ($inline['dynamic']) {
            $this->warnings[] = [
                'route_id' => $id,
                'code' => 'inline_rules_dynamic',
                'message' => "{$where} validates with rules built at runtime; only a literal array passed to validate() can be read.",
            ];
        }
        if ($inline['unreadable'] !== []) {
            $this->warnings[] = [
                'route_id' => $id,
                'code' => 'inline_rules_partial',
                'message' => "Some rules for ".implode(', ', $inline['unreadable'])." in {$where} aren't constant (closures, variables) and were left out.",
            ];
        }
        if ($inline['rules'] === [] && $inline['dynamic']) {
            return ['form_request' => null, 'rules' => null, 'rules_source' => null];
        }

        return ['form_request' => null, 'rules' => $this->rules->normalize($inline['rules']), 'rules_source' => 'inline'];
    }

    /**
     * Null (plus a warning) when rules() depends on the live request: route
     * parameters, the authenticated user, a custom constructor…
     *
     * @return ?array<string, string[]>
     */
    private function rulesFor(string $formRequest, string $id): ?array
    {
        try {
            return $this->rules->extract($formRequest);
        } catch (Throwable $e) {
            $this->warnings[] = [
                'route_id' => $id,
                'code' => 'rules_need_request',
                'message' => "Could not read {$formRequest}::rules() outside a request: {$e->getMessage()}",
            ];

            return null;
        }
    }

    /**
     * The first FormRequest type-hinted on the action. Laravel's method injection
     * builds and validates exactly this class before the action runs.
     */
    private function formRequest(Route $route): ?string
    {
        $function = $this->actions->reflect($route);

        foreach ($function?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();

            // Union/intersection types (A|B) aren't ReflectionNamedType; Laravel can't inject those either.
            if ($type instanceof ReflectionNamedType
                && ! $type->isBuiltin()
                && is_subclass_of($type->getName(), FormRequest::class)) {
                return $type->getName();
            }
        }

        return null;
    }

    private function isIncludedUri(Route $route): bool
    {
        return $this->includedUris === [] || Str::is($this->includedUris, $route->uri());
    }

    private function isExcludedUri(Route $route): bool
    {
        return $this->excludedUris !== [] && Str::is($this->excludedUris, $route->uri());
    }

    /**
     * The dashboard's own routes (/riven/...). Checked by namespace because the
     * vendor check misses a symlinked path repository.
     */
    private function isRivenDashboard(Route $route): bool
    {
        $controller = $route->getAction('controller');

        return is_string($controller) && str_starts_with($controller, 'Riven\\Http\\');
    }

    private function isVendorAction(Route $route): bool
    {
        if ($this->vendorPath === null) {
            return false;
        }

        $file = $this->actionFile($route);

        return $file !== null && str_starts_with($file, $this->vendorPath.DIRECTORY_SEPARATOR);
    }

    /**
     * The file the route's action is defined in, or null if it can't be determined
     * (or the action is a framework controller that backs app routes).
     */
    private function actionFile(Route $route): ?string
    {
        $uses = $route->getAction('uses');

        // Cached routes store closures serialized, not as Closure instances.
        if ($uses instanceof Closure) {
            return (new ReflectionFunction($uses))->getFileName() ?: null;
        }

        $class = $route->getControllerClass();
        $class = $class === null ? null : ltrim($class, '\\');

        if ($class === null || in_array($class, self::APP_ROUTE_CONTROLLERS, true) || ! class_exists($class)) {
            return null;
        }

        return (new ReflectionClass($class))->getFileName() ?: null;
    }
}
