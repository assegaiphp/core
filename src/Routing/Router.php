<?php

namespace Assegai\Core\Routing;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\HostParam;
use Assegai\Core\Attributes\Http\All;
use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Delete;
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\Http\Head;
use Assegai\Core\Attributes\Http\Header;
use Assegai\Core\Attributes\Http\HttpCode;
use Assegai\Core\Attributes\Http\Options;
use Assegai\Core\Attributes\Http\Patch;
use Assegai\Core\Attributes\Http\Post;
use Assegai\Core\Attributes\Http\Put;
use Assegai\Core\Attributes\Http\Query;
use Assegai\Core\Attributes\Http\Redirect;
use Assegai\Core\Attributes\Http\Sse;
use Assegai\Core\Attributes\Param;
use Assegai\Core\Attributes\Req;
use Assegai\Core\Attributes\Res;
use Assegai\Core\Attributes\ResponseStatus;
use Assegai\Core\Attributes\UseFilters;
use Assegai\Core\Attributes\UseGuards;
use Assegai\Core\Attributes\UseInterceptors;
use Assegai\Core\Consumers\GuardsConsumer;
use Assegai\Core\Consumers\MiddlewareConsumer;
use Assegai\Core\ControllerManager;
use Assegai\Core\Enumerations\Http\RequestMethod;
use Assegai\Core\Exceptions\Container\ContainerException;
use Assegai\Core\Exceptions\Container\EntryNotFoundException;
use Assegai\Core\Exceptions\Http\ForbiddenException;
use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Exceptions\Http\NotFoundException;
use Assegai\Core\Exceptions\Filters\ExceptionFilterBinding;
use Assegai\Core\Exceptions\Filters\ExceptionFilterMetadata;
use Assegai\Core\Exceptions\InterceptorException;
use Assegai\Core\Exceptions\Interfaces\ExceptionFilterInterface;
use Assegai\Core\Exceptions\RenderingException;
use Assegai\Core\ExecutionContext;
use Assegai\Core\Http\HttpStatus;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Responses\Responders\Responder;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Injector;
use Assegai\Core\Interceptors\InterceptorsConsumer;
use Assegai\Core\Interfaces\IOnGuard;
use Assegai\Core\Interfaces\IPipeTransform;
use Assegai\Core\Interfaces\MiddlewareInterface;
use Assegai\Core\ModuleManager;
use Assegai\Core\Util\TypeManager;
use Assegai\Core\Util\Validator;
use Exception;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionUnionType;
use stdClass;
use Symfony\Component\Console\Output\ConsoleOutput;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use WeakMap;

/**
 * The Router class is responsible for routing incoming requests to the appropriate controller and handler.
 *
 * @package Assegai\Core\Routing
 */
final class Router
{
    private const int STATIC_ROUTE_PRIORITY = 300;
    private const int CONSTRAINED_DYNAMIC_ROUTE_PRIORITY = 200;
    private const int DYNAMIC_ROUTE_PRIORITY = 100;
    private const int WILDCARD_ROUTE_PRIORITY = -1;
    private const int HANDLER_DEFAULT_STATUS_PRIORITY = 10;
    private const int HANDLER_EXPLICIT_METADATA_PRIORITY = 20;

    /**
     * @var Router|null The Router instance.
     */
    private static ?Router $instance = null;
    /**
     * @var Injector The injector instance.
     */
    private Injector $injector;
    /**
     * @var GuardsConsumer The guards consumer instance.
     */
    private GuardsConsumer $guardsConsumer;
    /**
     * @var InterceptorsConsumer The interceptors consumer instance.
     */
    private InterceptorsConsumer $interceptorsConsumer;
    /**
     * @var ControllerManager The controller manager instance.
     */
    private ControllerManager $controllerManager;
    /**
     * @var ModuleManager The module manager instance.
     */
    private ModuleManager $moduleManager;
    /**
     * @var array The global pipes.
     */
    private array $globalPipes = [];
    /**
     * @var array The global interceptors.
     */
    private array $globalInterceptors = [];
    /** @var array<int, ExceptionFilterBinding> The global exception filters. */
    private array $globalFilters = [];
    private ?object $activeController = null;
    private ?ReflectionMethod $activeHandler = null;
    private ?MiddlewareConsumer $middlewareConsumer = null;
    /**
     * @var array<string, array{matched_segments: int, route_length: int, specificity: int, host_specificity: int, host_params: array<int|string, string>, has_handler_match: bool}|null> Controller match metadata cached for the active request.
     */
    private array $controllerCandidateMatchCache = [];
    /**
     * @var WeakMap<object, array{id: string, module: string, controller: ReflectionClass<object>, local_path: string, resolved_path: string, hosts: array<int, string>, host_groups: array<int, array<int, string>>}>
     */
    private WeakMap $activatedControllerRouteContexts;

    private final function __construct(
        ?Injector $injector = null,
        ?ControllerManager $controllerManager = null,
        ?ModuleManager $moduleManager = null,
    )
    {
        $this->injector = $injector ?? Injector::getInstance();
        $this->interceptorsConsumer = InterceptorsConsumer::getInstance();
        $this->guardsConsumer = GuardsConsumer::getInstance();
        $this->controllerManager = $controllerManager ?? ControllerManager::getInstance();
        $this->moduleManager = $moduleManager ?? ModuleManager::getInstance();
        $this->activatedControllerRouteContexts = new WeakMap();
    }

    /**
     * @return Router
     */
    public static function getInstance(): Router
    {
        if (!self::$instance) {
            self::$instance = new Router();
        }

        return self::$instance;
    }

    /**
     * Creates a fresh router and promotes it to the active singleton for compatibility.
     *
     * @param Injector|null $injector
     * @param ControllerManager|null $controllerManager
     * @param ModuleManager|null $moduleManager
     * @return Router
     */
    public static function createFresh(
        ?Injector $injector = null,
        ?ControllerManager $controllerManager = null,
        ?ModuleManager $moduleManager = null,
    ): Router
    {
        self::$instance = new Router($injector, $controllerManager, $moduleManager);
        return self::$instance;
    }

    /**
     * Clears route-scoped state before a new request is processed.
     */
    public function resetRequestState(): void
    {
        $this->activeController = null;
        $this->activeHandler = null;
    }

    /**
     * Redirects the client to the given URL.
     *
     * @param string $url The URL to redirect the client to.
     * @param int|null $statusCode The status code to be used for the redirect.
     * @return void
     * @throws ReflectionException
     * @throws RenderingException
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    public static function redirectTo(string $url, ?int $statusCode = null): void
    {
        $response = Response::resolveCurrent();
        $response->reset();
        $response->redirect($url, $statusCode ?? 302);
        Responder::resolveCurrent()->respond($response);
    }

    /**
     * @return Request
     */
    public function getRequest(): Request
    {
        return Request::resolveCurrent();
    }

    /**
     * Sets the middleware consumer that should be consulted before handler execution.
     *
     * @param MiddlewareConsumer|null $middlewareConsumer
     * @return void
     */
    public function setMiddlewareConsumer(?MiddlewareConsumer $middlewareConsumer): void
    {
        $this->middlewareConsumer = $middlewareConsumer;
    }

    /**
     * Determines the controller to be activated based on the given request.
     *
     * @param Request $request The request to be processed.
     * @param ReflectionClass[] $controllerTokensList A list of controller reflection instances.
     * @return object The activated controller.
     * @throws ContainerException If there was an error during dependency injection.
     * @throws NotFoundException
     * @throws ReflectionException
     * @throws HttpException
     */
    public function getActivatedController(Request $request, array $controllerTokensList): object
    {
        $this->controllerCandidateMatchCache = [];
        $activatedRouteContext = $this->getActivatedControllerRouteContext($request);

        if (is_null($activatedRouteContext)) {
            $request->clearHostParams();
            throw new NotFoundException(path: $request->getPath());
        }

        $controllerMatch = $this->getControllerCandidateMatchData($activatedRouteContext, $request);
        $request->setHostParams($controllerMatch['host_params'] ?? []);
        $controller = $this->activateController($activatedRouteContext['controller']);
        $this->activatedControllerRouteContexts[$controller] = $activatedRouteContext;

        return $controller;
    }

    /**
     * Selects the best controller route while traversing each distinct module mount at most once.
     *
     * @param Request $request
     * @return array{id: string, module: string, controller: ReflectionClass<object>, local_path: string, resolved_path: string, hosts: array<int, string>, host_groups: array<int, array<int, string>>}|null
     * @throws HttpException
     * @throws ReflectionException
     */
    private function getActivatedControllerRouteContext(Request $request): ?array
    {
        $rootContextId = $this->controllerManager->getRootModuleRouteContextId();

        if (is_null($rootContextId) && !empty($this->moduleManager->getModuleTokens())) {
            $this->controllerManager->buildControllerTokensList($this->moduleManager->getModuleTokens());
            $rootContextId = $this->controllerManager->getRootModuleRouteContextId();
        }

        if (is_null($rootContextId)) {
            return null;
        }

        $pendingContextIds = [$rootContextId];
        $visitedContextIds = [];
        $bestMatch = null;

        while ($moduleContextId = array_pop($pendingContextIds)) {
            if (isset($visitedContextIds[$moduleContextId])) {
                continue;
            }

            $visitedContextIds[$moduleContextId] = true;
            $moduleContext = $this->controllerManager->getModuleRouteContext($moduleContextId);

            if (is_null($moduleContext)) {
                continue;
            }

            foreach ($moduleContext['controllers'] as $controllerContextId) {
                $controllerContext = $this->controllerManager->getControllerRouteContext($controllerContextId);

                if (is_null($controllerContext) || !$this->canActivateController($controllerContext, $request)) {
                    continue;
                }

                $bestMatch = $this->preferControllerMatch($request, $bestMatch, $controllerContext);
            }

            foreach ($moduleContext['imports'] as $importContextId) {
                if (isset($visitedContextIds[$importContextId])) {
                    continue;
                }

                $importContext = $this->controllerManager->getModuleRouteContext($importContextId);

                if (is_null($importContext) || !$this->requestMatchesModuleBranch($request, $importContext)) {
                    continue;
                }

                $pendingContextIds[] = $importContextId;
            }
        }

        return $bestMatch;
    }

    /**
     * Determines if the given controller can be activated.
     *
     * @param array{id: string, module: string, controller: ReflectionClass<object>, local_path: string, resolved_path: string, hosts: array<int, string>, host_groups: array<int, array<int, string>>} $controllerContext
     * @param Request $request
     * @return bool True if the controller can be activated, false otherwise.
     */
    private function canActivateController(array $controllerContext, Request $request): bool
    {
        return !is_null($this->getControllerCandidateMatchData($controllerContext, $request));
    }

    /**
     * Returns controller match metadata for the current request, including host-level constraints.
     *
     * Prefix-only matches are still returned so unknown child paths can fall back to the last matched
     * ancestor controller. When a controller has a matching handler, the full controller+handler route
     * is used for ranking so a prefix-only child controller cannot shadow a valid parent handler.
     *
     * @param array{id: string, module: string, controller: ReflectionClass<object>, local_path: string, resolved_path: string, hosts: array<int, string>, host_groups: array<int, array<int, string>>} $controllerContext
     * @param Request $request
     * @return array{matched_segments: int, route_length: int, specificity: int, host_specificity: int, host_params: array<int|string, string>, has_handler_match: bool}|null
     */
    private function getControllerCandidateMatchData(array $controllerContext, Request $request): ?array
    {
        $cacheKey = implode("\0", [
            $controllerContext['id'],
            $request->getMethod()->value,
            $request->getHostName(),
            $request->getPath(),
        ]);

        if (array_key_exists($cacheKey, $this->controllerCandidateMatchCache)) {
            return $this->controllerCandidateMatchCache[$cacheKey];
        }

        $controllerPrefix = $controllerContext['resolved_path'];
        $pathMatch = $this->matchRoutePath(route: $controllerPrefix, path: $request->getPath(), allowPartial: true);

        if (is_null($pathMatch)) {
            return $this->controllerCandidateMatchCache[$cacheKey] = null;
        }

        $hostMatch = $this->getControllerHostMatchData($controllerContext, $request);

        if (is_null($hostMatch)) {
            return $this->controllerCandidateMatchCache[$cacheKey] = null;
        }

        $handlerMatch = $this->getBestHandlerMatchData(
            $controllerContext['controller'],
            $request,
            $controllerPrefix,
        );
        $routeMatch = $handlerMatch ?? [
            'matched_segments' => count($this->getPathSegments($controllerPrefix)),
            'route_length' => strlen($controllerPrefix),
            'specificity' => $this->getRouteSpecificityScore($controllerPrefix),
        ];

        return $this->controllerCandidateMatchCache[$cacheKey] = [
            'matched_segments' => $routeMatch['matched_segments'],
            'route_length' => $routeMatch['route_length'],
            'specificity' => $routeMatch['specificity'],
            'host_specificity' => $hostMatch['specificity'],
            'host_params' => $hostMatch['params'],
            'has_handler_match' => !is_null($handlerMatch),
        ];
    }

    /**
     * Returns the path prefix for the given controller.
     * @param object $controller The controller to get the path prefix for.
     * @return string The path prefix for the given controller.
     */
    private function getControllerPrefix(object $controller): string
    {
        $reflectionController = $controller instanceof ReflectionClass ? $controller : new ReflectionClass($controller);

        if (!($controller instanceof ReflectionClass) && isset($this->activatedControllerRouteContexts[$controller])) {
            return $this->activatedControllerRouteContexts[$controller]['resolved_path'];
        }

        $resolvedPrefix = $this->controllerManager->getResolvedControllerPath($reflectionController->getName());

        if ($resolvedPrefix) {
            return $resolvedPrefix;
        }

        $attributes = $reflectionController->getAttributes(Controller::class);

        if (!$attributes) {
            $attributes = $reflectionController->getAttributes(\Assegai\Attributes\Controller::class);
        }

        foreach ($attributes as $attribute) {
            $instance = $attribute->newInstance();
            return $this->normalizePath($instance->path ?? '/');
        }

        return '/';
    }

    /**
     * Normalizes a route path to a leading-slash form.
     *
     * @param string $path
     * @return string
     */
    private function normalizePath(string $path): string
    {
        $trimmedPath = trim($path);

        if ($trimmedPath === '' || $trimmedPath === '/') {
            return '/';
        }

        return '/' . trim($trimmedPath, '/');
    }

    /**
     * Matches a route template against a request path and returns extracted params on success.
     *
     * @param string $route
     * @param string $path
     * @param bool $allowPartial
     * @return array<int|string, string>|null
     */
    private function matchRoutePath(string $route, string $path, bool $allowPartial = false): ?array
    {
        $routeSegments = $this->getPathSegments($route);
        $pathSegments = $this->getPathSegments($path);

        if (empty($routeSegments)) {
            return ($allowPartial || empty($pathSegments)) ? [] : null;
        }

        $params = [];
        $paramIndex = 0;

        foreach ($routeSegments as $index => $routeSegment) {
            $segmentMeta = $this->parseRouteSegment($routeSegment);

            if ($segmentMeta['type'] === 'wildcard') {
                $wildcardPath = implode('/', array_slice($pathSegments, $index));
                $params[$paramIndex++] = $wildcardPath;
                $params['*'] = $wildcardPath;
                return $params;
            }

            if (!isset($pathSegments[$index])) {
                return null;
            }

            $pathSegment = $pathSegments[$index];

            if ($segmentMeta['type'] === 'dynamic') {
                if (
                    !empty($segmentMeta['constraint']) &&
                    !$this->matchesRouteConstraint($segmentMeta['constraint'], $pathSegment)
                ) {
                    return null;
                }

                $key = $segmentMeta['name'];
                $params[$paramIndex++] = $pathSegment;
                $params[$key] = $pathSegment;
                continue;
            }

            if ($segmentMeta['value'] !== $pathSegment) {
                return null;
            }
        }

        if (!$allowPartial && count($pathSegments) !== count($routeSegments)) {
            return null;
        }

        return $params;
    }

    /**
     * Splits the given path into URI segments for prefix comparisons.
     *
     * @param string $path
     * @return string[]
     */
    private function getPathSegments(string $path): array
    {
        $normalizedPath = trim($path, '/');

        if ($normalizedPath === '') {
            return [];
        }

        return array_values(array_filter(explode('/', $normalizedPath), static fn(string $segment) => $segment !== ''));
    }

    /**
     * Parses a route segment and returns its matching metadata.
     *
     * Supported constrained dynamic syntax uses angle brackets, for example `:id<int>` or `:slug<uuid>`.
     *
     * @param string $segment
     * @return array{constraint: string|null, name: string|null, type: 'dynamic'|'static'|'wildcard', value: string}
     * @throws HttpException
     */
    private function parseRouteSegment(string $segment): array
    {
        return RoutePattern::parseSegment($segment);
    }

    /**
     * Determines if a path segment satisfies the named built-in route constraint.
     *
     * @param string $constraint
     * @param string $value
     * @return bool
     */
    private function matchesRouteConstraint(string $constraint, string $value): bool
    {
        return RoutePattern::matchesConstraint($constraint, $value);
    }

    /**
     * Matches the controller's configured host pattern(s) against the current request host.
     *
     * @param array{id: string, module: string, controller: ReflectionClass<object>, local_path: string, resolved_path: string, hosts: array<int, string>, host_groups: array<int, array<int, string>>} $controllerContext
     * @param Request $request
     * @return array{params: array<int|string, string>, specificity: int}|null
     */
    private function getControllerHostMatchData(array $controllerContext, Request $request): ?array
    {
        return $this->matchHostGroups(
            $controllerContext['host_groups'],
            $request,
        );
    }

    /**
     * Matches precomputed host constraint groups against the current request host.
     *
     * Each group is an AND of host patterns; groups themselves are OR alternatives.
     *
     * @param array<int, array<int, string>> $hostGroups
     * @param Request $request
     * @return array{params: array<int|string, string>, specificity: int}|null
     */
    private function matchHostGroups(array $hostGroups, Request $request): ?array
    {
        if (empty($hostGroups)) {
            return [
                'params' => [],
                'specificity' => 0,
            ];
        }

        $bestMatch = null;
        $requestHost = $request->getHostName();

        foreach ($hostGroups as $hostGroup) {
            $groupParams = [];
            $groupSpecificity = 0;
            $groupMatched = true;

            foreach ($hostGroup as $hostPattern) {
                $match = $this->matchHostPattern($hostPattern, $requestHost);

                if (is_null($match)) {
                    $groupMatched = false;
                    break;
                }

                $groupParams = array_merge($groupParams, $match['params']);
                $groupSpecificity += $match['specificity'];
            }

            if (!$groupMatched) {
                continue;
            }

            $match = [
                'params' => $groupParams,
                'specificity' => $groupSpecificity,
            ];

            if (is_null($bestMatch) || $match['specificity'] > $bestMatch['specificity']) {
                $bestMatch = $match;
            }
        }

        return $bestMatch;
    }

    /**
     * Matches a host template such as `:account.example.com` against the request host.
     *
     * @param string $pattern
     * @param string $host
     * @return array{params: array<int|string, string>, specificity: int}|null
     */
    private function matchHostPattern(string $pattern, string $host): ?array
    {
        $patternLabels = $this->getHostLabels($pattern);
        $hostLabels = $this->getHostLabels($host);

        if (count($patternLabels) !== count($hostLabels)) {
            return null;
        }

        $params = [];
        $paramIndex = 0;
        $specificity = 0;

        foreach ($patternLabels as $index => $patternLabel) {
            $hostLabel = $hostLabels[$index];

            $labelMeta = $this->parseHostLabel($patternLabel);

            if ($labelMeta['type'] === 'wildcard') {
                continue;
            }

            if ($labelMeta['type'] === 'dynamic') {
                if (
                    !empty($labelMeta['constraint']) &&
                    !$this->matchesRouteConstraint($labelMeta['constraint'], $hostLabel)
                ) {
                    return null;
                }

                $key = $labelMeta['name'];
                $params[$paramIndex++] = $hostLabel;
                $params[$key] = $hostLabel;
                $specificity += empty($labelMeta['constraint']) ? 10 : 20;
                continue;
            }

            if ($labelMeta['value'] !== $hostLabel) {
                return null;
            }

            $specificity += 100;
        }

        return [
            'params' => $params,
            'specificity' => $specificity,
        ];
    }

    /**
     * Parses a host pattern label and returns its matching metadata.
     *
     * @param string $label
     * @return array{constraint: string|null, name: string|null, type: 'dynamic'|'static'|'wildcard', value: string}
     * @throws HttpException
     */
    private function parseHostLabel(string $label): array
    {
        return RoutePattern::parseHostLabel($label);
    }

    /**
     * Splits a host string into normalized labels for matching.
     *
     * @param string $host
     * @return array<int, string>
     */
    private function getHostLabels(string $host): array
    {
        $host = strtolower(trim($host));
        $host = rtrim($host, '.');
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;

        if ($host === '') {
            return [];
        }

        return array_values(array_filter(explode('.', $host), 'strlen'));
    }

    /**
     * Calculates a specificity score where static segments outrank constrained params, which outrank unconstrained params.
     *
     * @param string $route
     * @return int
     * @throws HttpException
     */
    private function getRouteSpecificityScore(string $route): int
    {
        $score = 0;

        foreach ($this->getPathSegments($route) as $segment) {
            $segmentMeta = $this->parseRouteSegment($segment);

            $score += match (true) {
                $segmentMeta['type'] === 'wildcard' => self::WILDCARD_ROUTE_PRIORITY,
                $segmentMeta['type'] === 'static' => self::STATIC_ROUTE_PRIORITY,
                !empty($segmentMeta['constraint']) => self::CONSTRAINED_DYNAMIC_ROUTE_PRIORITY,
                default => self::DYNAMIC_ROUTE_PRIORITY,
            };
        }

        return $score;
    }

    /**
     * Chooses the more specific controller match for the current request.
     *
     * @param Request $request
     * @param array{id: string, module: string, controller: ReflectionClass<object>, local_path: string, resolved_path: string, hosts: array<int, string>, host_groups: array<int, array<int, string>>}|null $currentBest
     * @param array{id: string, module: string, controller: ReflectionClass<object>, local_path: string, resolved_path: string, hosts: array<int, string>, host_groups: array<int, array<int, string>>}|null $candidate
     * @return array{id: string, module: string, controller: ReflectionClass<object>, local_path: string, resolved_path: string, hosts: array<int, string>, host_groups: array<int, array<int, string>>}|null
     */
    private function preferControllerMatch(
        Request $request,
        ?array  $currentBest,
        ?array  $candidate
    ): ?array
    {
        if (is_null($candidate)) {
            return $currentBest;
        }

        if (is_null($currentBest)) {
            return $candidate;
        }

        $candidateMatch = $this->getControllerCandidateMatchData($candidate, $request);
        $currentBestMatch = $this->getControllerCandidateMatchData($currentBest, $request);

        if (is_null($candidateMatch)) {
            return $currentBest;
        }

        if (is_null($currentBestMatch)) {
            return $candidate;
        }

        if ($this->isBetterRouteMatch($candidateMatch, $currentBestMatch)) {
            return $candidate;
        }

        return $currentBest;
    }

    /**
     * Determines whether a candidate route match is more specific than the current best match.
     *
     * @param array{matched_segments: int, route_length: int, specificity: int, host_specificity?: int, has_handler_match?: bool} $candidate
     * @param array{matched_segments: int, route_length: int, specificity: int, host_specificity?: int, has_handler_match?: bool} $currentBest
     * @return bool
     */
    private function isBetterRouteMatch(array $candidate, array $currentBest): bool
    {
        $candidateHasHandlerMatch = $candidate['has_handler_match'] ?? false;
        $currentBestHasHandlerMatch = $currentBest['has_handler_match'] ?? false;

        if ($candidateHasHandlerMatch !== $currentBestHasHandlerMatch) {
            return $candidateHasHandlerMatch;
        }

        if ($candidate['specificity'] > $currentBest['specificity']) {
            return true;
        }

        if ($candidate['specificity'] < $currentBest['specificity']) {
            return false;
        }

        if ($candidate['matched_segments'] > $currentBest['matched_segments']) {
            return true;
        }

        if ($candidate['matched_segments'] < $currentBest['matched_segments']) {
            return false;
        }

        $candidateHostSpecificity = $candidate['host_specificity'] ?? 0;
        $currentHostSpecificity = $currentBest['host_specificity'] ?? 0;

        if ($candidateHostSpecificity > $currentHostSpecificity) {
            return true;
        }

        if ($candidateHostSpecificity < $currentHostSpecificity) {
            return false;
        }

        return $candidate['route_length'] > $currentBest['route_length'];
    }

    /**
     * Determines if the current request can continue down the imported module branch.
     *
     * @param Request $request
     * @param array{id: string, module: string, prefix: string, host_groups: array<int, array<int, string>>, import_host_groups: array<int, array<int, string>>, controllers: array<int, string>, imports: array<int, string>} $moduleContext
     * @return bool
     */
    private function requestMatchesModuleBranch(Request $request, array $moduleContext): bool
    {
        if (is_null(
            $this->matchRoutePath(
                route: $moduleContext['prefix'],
                path: $request->getPath(),
                allowPartial: true,
            )
        )) {
            return false;
        }

        return !is_null(
            $this->matchHostGroups(
                $moduleContext['host_groups'],
                $request,
            )
        );
    }

    /**
     * Activates the given controller.
     *
     * @param ReflectionClass $reflectionController The reflection instance of the controller to be activated.
     * @return object Returns an instance of the activated controller
     * @throws ReflectionException
     */
    private function activateController(ReflectionClass $reflectionController): object
    {
        $dependencies = [];

        if ($constructor = $reflectionController->getConstructor()) {
            $constructorParams = $constructor->getParameters();

            # Instantiate attributes
            $controllerReflectionAttributes = $reflectionController->getAttributes();
            $controllerAttributes = [];

            foreach ($controllerReflectionAttributes as $controllerAttribute) {
                $controllerAttributes[] = $controllerAttribute->newInstance();
            }

            foreach ($constructorParams as $param) {
                try {
                    $dependencies[] = $this->injector->resolveForConsumer($reflectionController->getName(), $param->getType()->getName());
                } catch (Exception $exception) {
                    throw new ContainerException(
                        sprintf(
                            'Failed to resolve %s for controller %s: %s',
                            $param->getType()?->getName() ?? '$unknown',
                            $reflectionController->getName(),
                            $exception->getMessage(),
                        ),
                        previous: $exception,
                    );
                }
            }
        }

        return $reflectionController->newInstanceArgs($dependencies);
    }

    /**
     * Returns the best matching handler metadata for a controller candidate without activating it.
     *
     * @param ReflectionClass<object> $reflectionController
     * @param Request $request
     * @return array{constraints: array<string, string>, matched_segments: int, params: array<int|string, string>, route_length: int, specificity: int}|null
     * @throws HttpException
     * @throws ReflectionException
     */
    private function getBestHandlerMatchData(
        ReflectionClass $reflectionController,
        Request $request,
        string $controllerPrefix,
    ): ?array
    {
        $bestMatch = null;

        foreach ($this->getControllerHandlerMethods($reflectionController) as $handler) {
            $matchData = $this->getHandlerMatchData(
                handler: $handler,
                controller: $reflectionController,
                request: $request,
                controllerPrefix: $controllerPrefix,
            );

            if (is_null($matchData)) {
                continue;
            }

            if (is_null($bestMatch) || $this->isBetterRouteMatch($matchData, $bestMatch)) {
                $bestMatch = $matchData;
            }
        }

        return $bestMatch;
    }

    /**
     * @param ReflectionMethod $handler
     * @param object $controller
     * @param Request $request
     * @return bool
     */
    public function canActivateHandler(ReflectionMethod $handler, object $controller, Request $request): bool
    {
        return !is_null($this->getHandlerMatchData(handler: $handler, controller: $controller, request: $request));
    }

    /**
     * Returns route match metadata for a handler candidate when it matches the incoming request.
     *
     * @param ReflectionMethod $handler
     * @param object $controller
     * @param Request $request
     * @return array{constraints: array<string, string>, matched_segments: int, params: array<int|string, string>, route_length: int, specificity: int}|null
     * @throws HttpException
     * @throws ReflectionException
     */
    private function getHandlerMatchData(
        ReflectionMethod $handler,
        object $controller,
        Request $request,
        ?string $controllerPrefix = null,
    ): ?array
    {
        $path = $this->normalizePath($request->getPath());
        $controllerPrefix ??= $this->getControllerPrefix(controller: $controller);
        $requestMapperAttribute = $this->getRequestMapperAttribute($handler, $request->getMethod());

        if (is_null($requestMapperAttribute)) {
            return null;
        }

        $handlerPath = $this->getRequestMapperPath($requestMapperAttribute);
        $controllerParams = $this->matchRoutePath(route: $controllerPrefix, path: $path, allowPartial: true);
        $remainingPath = $this->getRemainingPath(path: $path, prefix: $controllerPrefix);
        $handlerParams = ($handlerPath === '' || $handlerPath === '/')
            ? ($remainingPath === '/' ? [] : null)
            : $this->matchRoutePath(route: $handlerPath, path: $remainingPath);

        $foundPathMatch = !is_null($controllerParams) && !is_null($handlerParams);

        if ($foundPathMatch === false && $handler->getShortName() === trim($remainingPath, '/')) {
            $foundPathMatch = true;
            $handlerParams = [];
        }

        if (!$foundPathMatch) {
            return null;
        }

        $handlerRoute = $this->combinePaths($controllerPrefix, $handlerPath);

        return [
            'constraints' => array_merge(
                $this->getRouteConstraintDefinitions($controllerPrefix),
                $this->getRouteConstraintDefinitions($handlerPath),
            ),
            'matched_segments' => count($this->getPathSegments($handlerRoute)),
            'params' => $this->mergeRouteParams($controllerParams ?? [], $handlerParams ?? []),
            'route_length' => strlen($handlerRoute),
            'specificity' => $this->getRouteSpecificityScore($handlerRoute),
        ];
    }

    /**
     * Merges controller and handler route params without letting an empty handler wildcard hide a
     * wildcard captured by a controller-level route prefix.
     *
     * @param array<int|string, string> $controllerParams
     * @param array<int|string, string> $handlerParams
     * @return array<int|string, string>
     */
    private function mergeRouteParams(array $controllerParams, array $handlerParams): array
    {
        if (($handlerParams['*'] ?? null) === '' && array_key_exists('*', $controllerParams)) {
            unset($handlerParams['*']);
        }

        return array_merge($controllerParams, $handlerParams);
    }

    /**
     * Returns the request-mapping attribute for a handler, optionally scoped to a specific request method.
     *
     * @param ReflectionMethod $handler
     * @param RequestMethod|null $requestMethod
     * @return ReflectionAttribute|null
     */
    private function getRequestMapperAttribute(
        ReflectionMethod $handler,
        ?RequestMethod   $requestMethod = null,
    ): ?ReflectionAttribute
    {
        foreach ($handler->getAttributes() as $attribute) {
            if (!Validator::isValidRequestMapperAttribute($attribute)) {
                continue;
            }

            if (!is_null($requestMethod) && !$this->attributeMatchesRequestMethod($attribute, $requestMethod)) {
                continue;
            }

            return $attribute;
        }

        return null;
    }

    /**
     * Determines whether a request-mapping attribute handles the given request method.
     *
     * @param ReflectionAttribute $attribute
     * @param RequestMethod $requestMethod
     * @return bool
     */
    private function attributeMatchesRequestMethod(ReflectionAttribute $attribute, RequestMethod $requestMethod): bool
    {
        return match ($requestMethod) {
            RequestMethod::OPTIONS => in_array($attribute->getName(), [All::class, Options::class], true),
            RequestMethod::GET => in_array($attribute->getName(), [All::class, Get::class, Sse::class], true),
            RequestMethod::POST => in_array($attribute->getName(), [All::class, Post::class], true),
            RequestMethod::PUT => in_array($attribute->getName(), [All::class, Put::class], true),
            RequestMethod::PATCH => in_array($attribute->getName(), [All::class, Patch::class], true),
            RequestMethod::DELETE => in_array($attribute->getName(), [All::class, Delete::class], true),
            RequestMethod::HEAD => in_array($attribute->getName(), [All::class, Head::class], true),
        };
    }

    /**
     * Resolves the route path declared by a request-mapping attribute without instantiating unrelated attributes.
     *
     * @param ReflectionAttribute $attribute
     * @return string
     */
    private function getRequestMapperPath(ReflectionAttribute $attribute): string
    {
        $arguments = $attribute->getArguments();

        return $arguments['path'] ?? $arguments[0] ?? '';
    }

    /**
     * Returns the request path remainder after removing the resolved controller prefix.
     *
     * @param string $path
     * @param string $prefix
     * @return string
     */
    private function getRemainingPath(string $path, string $prefix): string
    {
        $pathSegments = $this->getPathSegments($path);
        $prefixSegments = $this->getPathSegments($prefix);
        $wildcardIndex = array_search('*', $prefixSegments, true);
        $consumedSegments = ($wildcardIndex === false) ? count($prefixSegments) : count($pathSegments);
        $remainingSegments = array_slice($pathSegments, $consumedSegments);

        return empty($remainingSegments) ? '/' : '/' . implode('/', $remainingSegments);
    }

    /**
     * Joins path fragments into a normalized absolute route path.
     *
     * @param string ...$paths
     * @return string
     */
    private function combinePaths(string ...$paths): string
    {
        $segments = [];

        foreach ($paths as $path) {
            $normalized = trim($path);

            if ($normalized === '' || $normalized === '/') {
                continue;
            }

            foreach (explode('/', trim($normalized, '/')) as $segment) {
                if ($segment === '') {
                    continue;
                }

                $segments[] = $segment;
            }
        }

        return empty($segments) ? '/' : '/' . implode('/', $segments);
    }

    /**
     * Returns the constrained params declared within a route template.
     *
     * @param string $route
     * @return array<string, string>
     * @throws HttpException
     */
    private function getRouteConstraintDefinitions(string $route): array
    {
        $definitions = [];

        foreach ($this->getPathSegments($route) as $segment) {
            $segmentMeta = $this->parseRouteSegment($segment);

            if ($segmentMeta['type'] === 'dynamic' && !empty($segmentMeta['constraint'])) {
                $definitions[$segmentMeta['name']] = $segmentMeta['constraint'];
            }
        }

        return $definitions;
    }

    /**
     * Handles an incoming client request using the given controller.
     *
     * @param Request $request The request to be processed.
     * @param object $controller The controller to handle the request.
     * @return Response The response to be sent back to the client.
     * @throws ContainerException If there was an error during dependency injection.
     * @throws EntryNotFoundException If a dependency was not found in the DI container.
     * @throws ForbiddenException If the request is forbidden.
     * @throws HttpException If there was an error processing the request.
     * @throws NotFoundException If the requested resource could not be found.
     * @throws ReflectionException If there was an error processing a reflection.
     */
    public function handleRequest(Request $request, object $controller): Response
    {
        $handlers = $this->getControllerHandlers(controller: $controller);
        $activatedHandler = $this->getActivatedHandler(handlers: $handlers, controller: $controller, request: $request);
        $this->activeController = $controller;
        $this->activeHandler = $activatedHandler;
        $response = Response::resolveCurrent();
        $response->reset();

        if (!$activatedHandler) {
            throw new NotFoundException($request->getPath());
        }

        $this->applyHandlerResponseMetadata($activatedHandler, $response, $request->getMethod());

        $handledResponse = $response;
        $shouldContinue = $this->runMiddleware(
            request: $request,
            response: $response,
            next: function () use ($request, $controller, $activatedHandler, &$handledResponse, $response): void {
                $handledResponse = $this->handleActivatedRoute($request, $controller, $activatedHandler, $response);
            }
        );

        $finalResponse = $shouldContinue ? $handledResponse : $response;

        return clone $finalResponse;
    }

    /**
     * @param object $controller
     * @return ReflectionMethod[] Returns a list of handlers belonging to the given controller
     */
    public function getControllerHandlers(object $controller): array
    {
        $reflectionClass = $controller instanceof ReflectionClass ? $controller : new ReflectionClass($controller);

        return $this->getControllerHandlerMethods($reflectionClass);
    }

    /**
     * @param ReflectionClass<object> $reflectionClass
     * @return ReflectionMethod[] Returns a list of request handlers belonging to the given controller.
     */
    private function getControllerHandlerMethods(ReflectionClass $reflectionClass): array
    {
        $handlers = [];
        $reflectionMethods = $reflectionClass->getMethods(ReflectionMethod::IS_PUBLIC);

        foreach ($reflectionMethods as $reflectionMethod) {
            if ($this->isValidHandler($reflectionMethod)) {
                $handlers[] = $reflectionMethod;
            }
        }

        return $handlers;
    }

    /**
     * @param ReflectionMethod $method
     * @return bool
     */
    public function isValidHandler(ReflectionMethod $method): bool
    {
        $attributes = $method->getAttributes();

        $foundRequestMapperAttribute = false;
        foreach ($attributes as $attribute) {
            if (Validator::isValidRequestMapperAttribute($attribute)) {
                $foundRequestMapperAttribute = true;
            }
        }

        return $foundRequestMapperAttribute;
    }

    /**
     * @param ReflectionMethod[] $handlers
     * @param object $controller
     * @param Request $request
     * @return ReflectionMethod|null
     */
    public function getActivatedHandler(array $handlers, object $controller, Request $request): ?ReflectionMethod
    {
        $bestHandler = null;
        $bestMatch = null;

        foreach ($handlers as $handler) {
            $matchData = $this->getHandlerMatchData(handler: $handler, controller: $controller, request: $request);

            if (is_null($matchData)) {
                continue;
            }

            if (is_null($bestMatch) || $this->isBetterRouteMatch($matchData, $bestMatch)) {
                $bestHandler = $handler;
                $bestMatch = $matchData;
            }
        }

        if ($bestHandler && $bestMatch) {
            $request->setParams($bestMatch['params']);
            $this->validateMatchedRouteConstraints($bestHandler, $bestMatch['constraints']);
            return $bestHandler;
        }

        $request->clearParams();

        return null;
    }

    /**
     * Validates that constrained route params are compatible with the selected handler's parameter declarations.
     *
     * @param ReflectionMethod $handler
     * @param array<string, string> $constraints
     * @return void
     * @throws HttpException
     */
    private function validateMatchedRouteConstraints(ReflectionMethod $handler, array $constraints): void
    {
        if (empty($constraints)) {
            return;
        }

        foreach ($handler->getParameters() as $parameter) {
            $routeParamName = $this->getHandlerRouteParameterName($parameter, $constraints);

            if (is_null($routeParamName)) {
                continue;
            }

            $constraint = $constraints[$routeParamName];

            if ($this->isConstraintTypeCompatible($constraint, $parameter)) {
                continue;
            }

            $parameterType = $parameter->getType();
            $typeName = match (true) {
                $parameterType instanceof ReflectionUnionType =>
                implode('|', array_map(static fn($type) => $type->getName(), $parameterType->getTypes())),
                is_null($parameterType) => 'mixed',
                default => $parameterType->getName(),
            };

            throw new HttpException(
                "Route constraint '$constraint' for parameter '$routeParamName' on {$handler->class}::{$handler->getName()} " .
                "conflicts with declared PHP type '$typeName'."
            );
        }
    }

    /**
     * Resolves the route parameter name associated with a handler parameter.
     *
     * @param ReflectionParameter $parameter
     * @param array<string, string> $constraints
     * @return string|null
     * @throws ReflectionException
     */
    private function getHandlerRouteParameterName(ReflectionParameter $parameter, array $constraints): ?string
    {
        foreach ($parameter->getAttributes(Param::class) as $attribute) {
            $attributeArgs = $attribute->getArguments();
            $key = $attributeArgs['key'] ?? $attributeArgs[0] ?? null;

            if ($key && array_key_exists($key, $constraints)) {
                return $key;
            }
        }

        return array_key_exists($parameter->getName(), $constraints) ? $parameter->getName() : null;
    }

    /**
     * Determines whether a constrained route parameter is compatible with the handler's PHP parameter type.
     *
     * @param string $constraint
     * @param ReflectionParameter $parameter
     * @return bool
     */
    private function isConstraintTypeCompatible(string $constraint, ReflectionParameter $parameter): bool
    {
        $parameterType = $parameter->getType();

        if (is_null($parameterType)) {
            return true;
        }

        $expectedTypeNames = match ($constraint) {
            'int' => ['int'],
            'slug', 'uuid', 'alpha', 'alnum', 'hex', 'ulid' => ['string'],
            default => ['string'],
        };

        if ($parameterType instanceof ReflectionUnionType) {
            foreach ($parameterType->getTypes() as $type) {
                if ($type->getName() === 'mixed' || in_array($type->getName(), $expectedTypeNames, true)) {
                    return true;
                }
            }

            return false;
        }

        return $parameterType->getName() === 'mixed' || in_array($parameterType->getName(), $expectedTypeNames, true);
    }

    /**
     * Applies route-level response metadata to the shared response before middleware and handler execution.
     *
     * @param ReflectionMethod $handler
     * @param Response $response
     * @param RequestMethod $requestMethod
     * @return void
     */
    private function applyHandlerResponseMetadata(
        ReflectionMethod $handler,
        Response         $response,
        RequestMethod    $requestMethod,
    ): void
    {
        $requestMapperAttribute = $this->getRequestMapperAttribute($handler, $requestMethod);

        if ($requestMapperAttribute) {
            $response->applyStatus(
                $this->getDefaultStatusForRequestMapper($requestMapperAttribute, $requestMethod),
                self::HANDLER_DEFAULT_STATUS_PRIORITY,
            );

            if ($requestMapperAttribute->getName() === Sse::class) {
                $response->setHeader('Content-Type', 'text/event-stream');
                $response->setHeader('Cache-Control', 'no-cache');
                $response->setHeader('Connection', 'keep-alive');
            }
        }

        foreach ($handler->getAttributes() as $attribute) {
            $instance = $attribute->newInstance();

            switch ($instance::class) {
                case HttpCode::class:
                case ResponseStatus::class:
                    $response->applyStatus($instance->code, self::HANDLER_EXPLICIT_METADATA_PRIORITY);
                    break;

                case Header::class:
                    $response->setHeader(
                        $instance->key,
                        $instance->value,
                        $instance->replace,
                        $instance->statusCode,
                    );
                    break;

                case Redirect::class:
                    $response->applyRedirect(
                        $instance->url,
                        $instance->status,
                        self::HANDLER_EXPLICIT_METADATA_PRIORITY,
                    );
                    break;
            }
        }
    }

    /**
     * Returns the default success status associated with a request-mapping attribute.
     *
     * @param ReflectionAttribute $attribute
     * @return int
     */
    private function getDefaultStatusForRequestMapper(
        ReflectionAttribute $attribute,
        RequestMethod       $requestMethod = RequestMethod::GET,
    ): int
    {
        return match ($attribute->getName()) {
            All::class => $requestMethod === RequestMethod::POST
                ? HttpStatus::createCreated()->code
                : HttpStatus::createOk()->code,
            Post::class => HttpStatus::createCreated()->code,
            default => HttpStatus::createOk()->code,
        };
    }

    /**
     * Runs the configured middleware chain for the current request.
     *
     * @param Request $request
     * @param Response $response
     * @param callable $next
     * @return bool True when the request should continue to the handler pipeline.
     * @throws ContainerException
     * @throws ReflectionException
     * @throws HttpException
     */
    public function runMiddleware(Request $request, Response $response, callable $next): bool
    {
        if (!$this->middlewareConsumer) {
            $next();
            return true;
        }

        $middleware = $this->middlewareConsumer->getMiddlewareForRequest($request);

        if (!$middleware) {
            $next();
            return true;
        }

        return $this->executeMiddlewareStack($middleware, $request, $response, $next);
    }

    /**
     * Executes the current middleware stack recursively so each middleware controls whether the chain continues.
     *
     * @param array<int, MiddlewareInterface|callable|class-string<MiddlewareInterface>> $middleware
     * @param Request $request
     * @param Response $response
     * @param callable $destination
     * @param int $index
     * @return bool
     * @throws ContainerException
     * @throws ReflectionException
     * @throws HttpException
     */
    private function executeMiddlewareStack(
        array    $middleware,
        Request  $request,
        Response $response,
        callable $destination,
        int      $index = 0,
    ): bool
    {
        if (!isset($middleware[$index])) {
            $destination();
            return true;
        }

        $shouldContinue = false;
        $next = function () use (&$shouldContinue, $middleware, $request, $response, $destination, $index): bool {
            $shouldContinue = $this->executeMiddlewareStack($middleware, $request, $response, $destination, $index + 1);

            return $shouldContinue;
        };

        $this->invokeMiddleware($middleware[$index], $request, $response, $next);

        return $shouldContinue;
    }

    /**
     * Invokes the given middleware definition, resolving class strings through the injector when possible.
     *
     * @param MiddlewareInterface|callable|class-string<MiddlewareInterface> $middleware
     * @param Request $request
     * @param Response $response
     * @param callable $next
     * @return void
     * @throws ContainerException
     * @throws ReflectionException
     * @throws HttpException
     */
    private function invokeMiddleware(
        object|string $middleware,
        Request       $request,
        Response      $response,
        callable      $next,
    ): void
    {
        if ($middleware instanceof MiddlewareInterface) {
            $middleware->use($request, $response, $next);
            return;
        }

        if (is_string($middleware) && !class_exists($middleware) && is_callable($middleware)) {
            $middleware($request, $response, $next);
            return;
        }

        if (is_string($middleware)) {
            $middleware = $this->resolveMiddlewareInstance($middleware);
        }

        if ($middleware instanceof MiddlewareInterface) {
            $middleware->use($request, $response, $next);
            return;
        }

        if (is_callable($middleware)) {
            $middleware($request, $response, $next);
            return;
        }

        throw new HttpException('Configured middleware must implement MiddlewareInterface or be callable.');
    }

    /**
     * Resolves a middleware class into an executable instance.
     *
     * @param class-string<MiddlewareInterface> $middlewareClass
     * @return object
     * @throws ContainerException
     * @throws ReflectionException
     */
    private function resolveMiddlewareInstance(string $middlewareClass): object
    {
        try {
            $resolved = $this->injector->resolve($middlewareClass);

            if ($resolved instanceof MiddlewareInterface || is_callable($resolved)) {
                return $resolved;
            }
        } catch (ContainerException) {
            // Fall back to direct instantiation for lightweight middleware classes.
        }

        $reflectionClass = new ReflectionClass($middlewareClass);
        $constructor = $reflectionClass->getConstructor();

        if (!$constructor || !$constructor->getParameters()) {
            return $reflectionClass->newInstance();
        }

        $dependencies = [];

        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();

            if (!$type || $type instanceof ReflectionUnionType || $type->isBuiltin()) {
                $dependencies[] = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;
                continue;
            }

            $dependencies[] = $this->injector->resolve($type->getName());
        }

        return $reflectionClass->newInstanceArgs($dependencies);
    }

    /**
     * Continues the request pipeline once middleware has allowed the request through.
     *
     * @param Request $request
     * @param object $controller
     * @param ReflectionMethod $activatedHandler
     * @param Response $response
     * @return Response
     * @throws ContainerException
     * @throws EntryNotFoundException
     * @throws ForbiddenException
     * @throws HttpException
     * @throws ReflectionException
     */
    private function handleActivatedRoute(
        Request          $request,
        object           $controller,
        ReflectionMethod $activatedHandler,
        Response         $response,
    ): Response
    {
        $controllerReflection = new ReflectionClass($controller);
        $context = $this->createContext(class: $controllerReflection, handler: $activatedHandler);

        # Consume controller guards
        $this->consumeControllerGuards($controllerReflection, $controller, $context);

        # Consume controller interceptors
        $controllerInterceptorCallHandlers = $this->consumeControllerInterceptors($controllerReflection, $context);

        # Consume handler guards
        $this->consumeHandlerGuards($activatedHandler, $context);

        # Consume handler interceptors
        $handlerInterceptorCallHandlers = [];
        $useInterceptorsAttributes = $activatedHandler->getAttributes(UseInterceptors::class);

        if ($useInterceptorsAttributes) {
            /** @var UseInterceptors $handlerUseInterceptorsInstance */
            $handlerUseInterceptorsInstance = $useInterceptorsAttributes[0]->newInstance();

            $handlerInterceptorCallHandlers =
                $this->interceptorsConsumer
                    ->intercept(
                        interceptors: $handlerUseInterceptorsInstance->interceptorsList,
                        context: $context
                    );
        }

        # Resolve handler parameters
        $dependencies = $this->resolveHandlerParameters($activatedHandler, $request);

        $result = $activatedHandler->invokeArgs($controller, $dependencies);

        if ($result instanceof Response) {
            return $result;
        }

        if (is_null($result)) {
            $result = [];
        }
        $context->switchToHttp()->getResponse()->setBody($result);

        # Run handler Interceptors
        /** @var callable $handler */
        foreach ($handlerInterceptorCallHandlers as $handler) {
            /** @var ExecutionContext $context */
            $context = $handler($context);
        }

        # Run controller Interceptors
        /** @var callable $handler */
        foreach ($controllerInterceptorCallHandlers as $handler) {
            /** @var ExecutionContext $context */
            $context = $handler($context);
        }

        return match (true) {
            $context instanceof ExecutionContext => $context->switchToHttp()->getResponse(),
            $context instanceof Response => $context,
            default => $response
        };
    }

    /**
     * @param ReflectionClass $class
     * @param ReflectionMethod $handler
     * @return ExecutionContext
     */
    private function createContext(ReflectionClass $class, ReflectionMethod $handler): ExecutionContext
    {
        return new ExecutionContext(class: $class, handler: $handler);
    }

    /**
     * Consumes the guards for the given controller.
     *
     * @param ReflectionClass $controllerReflection The reflection instance of the controller.
     * @param object $controller The controller instance.
     * @param ExecutionContext $context The execution context.
     * @return void
     * @throws ForbiddenException If the request is forbidden.
     */
    private function consumeControllerGuards(ReflectionClass $controllerReflection, object $controller, ExecutionContext $context): void
    {
        $useGuardsAttributes = $controllerReflection->getAttributes(UseGuards::class);
        if ($useGuardsAttributes) {
            /** @var UseGuards $controllerUseGuardsInstance */
            $controllerUseGuardsInstance = $useGuardsAttributes[0]->newInstance();

            if (!$this->guardsConsumer->canActivate(guards: $controllerUseGuardsInstance->guards, context: $context)) {
                if ($controller instanceof IOnGuard) {
                    $controller->onGuard(context: $context);
                } else {
                    throw new $controllerUseGuardsInstance->exceptionClassName();
                }
            }
        }
    }

    /**
     * Consumes the guards for the given handler.
     *
     * @param ReflectionMethod $activatedHandler The activated handler.
     * @param ExecutionContext $context The execution context.
     * @return void
     */
    private function consumeHandlerGuards(ReflectionMethod $activatedHandler, ExecutionContext $context): void
    {
        $useGuardsAttributes = $activatedHandler->getAttributes(UseGuards::class);

        if ($useGuardsAttributes) {
            /** @var UseGuards $handlerUseGuardsAttribute */
            $handlerUseGuardsAttribute = $useGuardsAttributes[0]->newInstance();

            if (!$this->guardsConsumer->canActivate(guards: $handlerUseGuardsAttribute->guards, context: $context)) {
                throw new $handlerUseGuardsAttribute->exceptionClassName();
            }
        }
    }

    /**
     * Consumes the interceptors for the given controller.
     *
     * @param ReflectionClass $controllerReflection The reflection instance of the controller.
     * @param ExecutionContext $context The execution context.
     * @return InterceptorsConsumer[] Returns a list of interceptor call handlers.
     * @throws ReflectionException
     * @throws InterceptorException
     */
    private function consumeControllerInterceptors(
        ReflectionClass  $controllerReflection,
        ExecutionContext $context
    ): array
    {
        $controllerInterceptorCallHandlers = [];

        if ($this->globalInterceptors) {
            $controllerInterceptorCallHandlers = $this->interceptorsConsumer->intercept(
                interceptors: $this->globalInterceptors,
                context: $context
            );
        }

        $useInterceptorsAttributes = $controllerReflection->getAttributes(UseInterceptors::class);

        if ($useInterceptorsAttributes) {
            /** @var UseInterceptors $controllerUseInterceptorsInstance */
            $controllerUseInterceptorsInstance = $useInterceptorsAttributes[0]->newInstance();

            $controllerInterceptorCallHandlers = [...$controllerInterceptorCallHandlers,
                ...$this->interceptorsConsumer
                    ->intercept(
                        interceptors: $controllerUseInterceptorsInstance->interceptorsList,
                        context: $context
                    )
            ];
        }

        return $controllerInterceptorCallHandlers;
    }

    /**
     * Resolves the dependencies for the given handler.
     *
     * @param ReflectionMethod $activatedHandler The reflection instance of the handler method.
     * @param Request $request The request to be processed.
     * @return array<int|string, mixed> The resolved dependencies for the handler.
     * @throws ContainerException If there was an error during dependency injection.
     * @throws EntryNotFoundException If a dependency was not found in the DI container.
     * @throws HttpException If there was an error processing the request.
     * @throws ReflectionException If there was an error processing a reflection.
     */
    private function resolveHandlerParameters(ReflectionMethod $activatedHandler, Request $request): array
    {
        $dependencies = [];

        $params = $activatedHandler->getParameters();

        foreach ($params as $param) {
            $paramIsUnionType = $param->getType() instanceof ReflectionUnionType;
            $paramAttributeReflections = $param->getAttributes();

            $paramTypeName = match (true) {
                $paramIsUnionType => $param->getType()->getTypes()[0]->getName(),
                !is_null($param->getType()) => $param->getType()->getName(),
                default => 'stdClass'
            };
            $isStandardClassType = is_subclass_of($paramTypeName, stdClass::class) || $paramTypeName === 'stdClass';

            $dependency = match (true) {
                $paramIsUnionType => match (true) {
                    $param->getType()->getTypes()[0]->isBuiltin(),
                    $param->getType()->getTypes()[1]->isBuiltin() => $this->injector->resolveBuiltIn($param, $request, true),
                },
                $param->getType()?->isBuiltin(),
                $isStandardClassType => $this->injector->resolveBuiltIn($param, $request),
                default => $this->injector->resolve($paramTypeName, $paramAttributeReflections)
            };

            $dependency = $this->bindRequestHandlerAttributes($param, $dependency, $request);
            $dependencies[] = $this->resolveRouteParameterFallback($param, $dependency, $request);
        }

        return $dependencies;
    }

    /**
     * Binds the request handler attributes to the given parameter.
     *
     * @param ReflectionParameter $param
     * @param mixed $dependency
     * @param Request $request
     * @return mixed
     * @throws EntryNotFoundException
     * @throws HttpException
     * @throws ReflectionException
     */
    private function bindRequestHandlerAttributes(ReflectionParameter $param, mixed $dependency, Request $request): mixed
    {
        $paramAttributes = $param->getAttributes();
        $paramTypeName = $param->getType() instanceof ReflectionUnionType
            ? $param->getType()->getTypes()[0]->getName()
            : $param->getType()?->getName();

        foreach ($paramAttributes as $attribute) {
            $paramAttributeArgs = $attribute->getArguments();
            $paramAttributeInstance = $attribute->newInstance();

            switch ($paramAttributeInstance::class) {
                case Param::class:
                    if (empty($paramAttributeArgs)) {
                        return ($paramTypeName === 'string')
                            ? json_encode($request->getParams())
                            : (object)$request->getParams();
                    }
                    return $request->getParams()[$paramAttributeInstance->key] ??
                        $request->getParams()[$param->getPosition()] ??
                        ($param->isOptional() ? $param->getDefaultValue() : null);

                case HostParam::class:
                    $hostParams = $request->getHostParams();

                    if (empty($paramAttributeArgs)) {
                        return ($paramTypeName === 'string')
                            ? json_encode($hostParams)
                            : (object)$hostParams;
                    }

                    return $hostParams[$paramAttributeInstance->key] ??
                        $hostParams[$param->getPosition()] ??
                        ($param->isOptional() ? $param->getDefaultValue() : null);

                case Query::class:
                    if (empty($paramAttributeArgs)) {
                        return ($paramTypeName === 'string')
                            ? json_encode($request->getQuery())
                            : $request->getQuery();
                    }

                    return $request->getQuery()->get($paramAttributeInstance->key) ??
                        ($param->isOptional() ? $param->getDefaultValue() : null);

                case Body::class:
                    $output = new ConsoleOutput();
                    $output->setDecorated(true);

                    if (empty($paramAttributeArgs)) {
                        $body = ($paramTypeName === 'string')
                            ? json_encode($request->getBody())
                            : $request->getBody();
                    } else {
                        $key = $param->getName();
                        $body = $paramAttributeInstance->value ?? null;

                        if ($paramAttributeInstance->pipes) {
                            if (is_array($paramAttributeInstance->pipes)) {
                                foreach ($paramAttributeInstance->pipes as $pipe) {
                                    $body = $this->transformBody($pipe, $body);
                                }
                            } else {
                                $body = $this->transformBody($paramAttributeInstance->pipes, $body);
                            }
                        }
                    }

                    return is_object($body) ? TypeManager::castObjectToUserType($body, $paramTypeName) : $body;

                case Req::class:
                    return $request;

                case Res::class:
                    return Response::resolveCurrent();

                default:
                    if (property_exists($paramAttributeInstance, 'value')) {
                        return $paramAttributeInstance->value;
                    }
//        case Request::class:
//          $dependency = $request;
//          break;
//        case Response::class:
//          $dependency = Response::getInstance();
//          break;
//        case Body::class:
//          $body = Request::getInstance()->getBody();
//          if ($body->value) {
//            $dependency = $body->value;
//          } else {
//            foreach ($body as $key => $value) {
//              if (property_exists($dependency, $key)) {
//                $dependency->$key = $value;
//              }
//            }
//          }
//          break;
            }
        }

        return $dependency;
    }

    /**
     * Transforms the given body using the given pipe.
     *
     * @param string|IPipeTransform $pipe The pipe to be used for transformation.
     * @param mixed $body The body to be transformed.
     * @param array|stdClass|null $metaData The body to be transformed.
     * @return mixed The transformed body.
     * @throws ContainerException
     * @throws ReflectionException
     */
    private function transformBody(string|IPipeTransform $pipe, mixed $body, array|stdClass|null $metaData = null): mixed
    {
        if (is_string($pipe)) {
            $pipe = $this->injector->resolve($pipe);
        }

        return $pipe->transform($body, $metaData);
    }

    /**
     * Falls back to extracted route params for plain scalar handler arguments.
     *
     * @param ReflectionParameter $param
     * @param mixed $dependency
     * @param Request $request
     * @return mixed
     * @throws ReflectionException
     */
    private function resolveRouteParameterFallback(ReflectionParameter $param, mixed $dependency, Request $request): mixed
    {
        if (!is_null($dependency)) {
            return $dependency;
        }

        $paramType = $param->getType();
        $canBindScalarRouteValue = match (true) {
            is_null($paramType) => true,
            $paramType instanceof ReflectionUnionType =>
            !empty(array_filter($paramType->getTypes(), static fn($type) => $type->isBuiltin() && $type->getName() !== 'null')),
            default => $paramType->isBuiltin(),
        };

        if (!$canBindScalarRouteValue) {
            return $dependency;
        }

        $requestParams = $request->getParams();
        $routeValue = $requestParams[$param->getName()] ?? $requestParams[$param->getPosition()] ?? null;

        if (is_null($routeValue)) {
            return $param->isOptional() ? $param->getDefaultValue() : null;
        }

        return $this->castRouteParameterValue($param, $routeValue);
    }

    /**
     * Casts an extracted route parameter to the handler parameter's declared scalar type.
     *
     * @param ReflectionParameter $param
     * @param mixed $value
     * @return mixed
     */
    private function castRouteParameterValue(ReflectionParameter $param, mixed $value): mixed
    {
        $paramType = $param->getType();

        if (is_null($paramType)) {
            return $value;
        }

        $typeName = match (true) {
            $paramType instanceof ReflectionUnionType => $this->getPreferredBuiltInTypeName($paramType),
            default => $paramType->getName(),
        };

        return match ($typeName) {
            'int' => (int)$value,
            'float' => (float)$value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool)$value,
            'string' => (string)$value,
            'array' => is_array($value) ? $value : [$value],
            default => $value,
        };
    }

    /**
     * Returns the first non-null builtin type name from a union declaration.
     *
     * @param ReflectionUnionType $unionType
     * @return string
     */
    private function getPreferredBuiltInTypeName(ReflectionUnionType $unionType): string
    {
        foreach ($unionType->getTypes() as $type) {
            if ($type->isBuiltin() && $type->getName() !== 'null') {
                return $type->getName();
            }
        }

        return $unionType->getTypes()[0]->getName();
    }

    /**
     * Adds global pipes to the router.
     *
     * @param array $pipes The list of global pipes to be added.
     * @return void
     */
    public function addGlobalPipes(array $pipes): void
    {
        $this->globalPipes = [...$this->globalPipes, ...$pipes];
    }

    /**
     * Adds global interceptors to the router.
     *
     * @param array $interceptors The list of global interceptors to be added.
     * @return void
     */
    public function addGlobalInterceptors(array $interceptors): void
    {
        $this->globalInterceptors = [...$this->globalInterceptors, ...$interceptors];
    }

    /**
     * @param array<int, ExceptionFilterBinding> $filters
     */
    public function addGlobalFilters(array $filters): void
    {
        $this->globalFilters = [...$this->globalFilters, ...$filters];
    }

    /**
     * Returns exception filters in handler, controller, then global precedence order.
     *
     * @return array<int, ExceptionFilterBinding>
     */
    public function getActiveExceptionFilterBindings(): array
    {
        $bindings = [];

        if ($this->activeHandler instanceof ReflectionMethod) {
            $bindings = [...$bindings, ...$this->getExceptionFilterBindings($this->activeHandler)];
        }

        if (is_object($this->activeController)) {
            $bindings = [
                ...$bindings,
                ...$this->getExceptionFilterBindings(new ReflectionClass($this->activeController)),
            ];
        }

        return [...$bindings, ...$this->globalFilters];
    }

    /**
     * @param ReflectionClass<object>|ReflectionMethod $reflector
     * @return array<int, ExceptionFilterBinding>
     */
    private function getExceptionFilterBindings(ReflectionClass|ReflectionMethod $reflector): array
    {
        $attributes = $reflector->getAttributes(UseFilters::class);

        if ($attributes === []) {
            return [];
        }

        /** @var UseFilters $useFilters */
        $useFilters = $attributes[0]->newInstance();
        $exceptionTypes = ExceptionFilterMetadata::getExceptionTypes($reflector);
        $bindings = [];

        foreach ($this->normalizeExceptionFilters($useFilters->filters) as $filter) {
            $bindings[] = new ExceptionFilterBinding($filter, $exceptionTypes);
        }

        return $bindings;
    }

    /**
     * @param class-string<ExceptionFilterInterface>|ExceptionFilterInterface|array<mixed> $filters
     * @return array<int, class-string<ExceptionFilterInterface>|ExceptionFilterInterface>
     */
    private function normalizeExceptionFilters(string|ExceptionFilterInterface|array $filters): array
    {
        $normalized = [];

        foreach (is_array($filters) ? $filters : [$filters] as $filter) {
            if (is_array($filter)) {
                $normalized = [...$normalized, ...$this->normalizeExceptionFilters($filter)];
                continue;
            }

            if ($filter instanceof ExceptionFilterInterface) {
                $normalized[] = $filter;
                continue;
            }

            if (is_string($filter) && is_a($filter, ExceptionFilterInterface::class, true)) {
                $normalized[] = $filter;
                continue;
            }

            throw new InvalidArgumentException(
                'Exception filters must be class names or instances of ExceptionFilterInterface.'
            );
        }

        return $normalized;
    }

    /**
     * @param ReflectionMethod $handler
     * @return string
     */
    private function getHandlerPath(ReflectionMethod $handler, ?RequestMethod $requestMethod = null): string
    {
        $requestMapperAttribute = $this->getRequestMapperAttribute($handler, $requestMethod);

        if ($requestMapperAttribute) {
            return $this->getRequestMapperPath($requestMapperAttribute);
        }

        return '';
    }

    /**
     * Returns the regular expression pattern for matching the given path.
     *
     * @param string $path The path to be matched.
     * @return string The regular expression pattern for matching the given path.
     */
    private function getPathMatchingPattern(string $path): string
    {
        // Remove trailing slash if it exists
        if (str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        // Replace `*` with `.+` to match any character one or more times
        $path = str_replace('*', '.+', $path);

        // Replace named placeholders with regex pattern to match any word characters one or more times
        return preg_replace(pattern: '/(\/?):\w+/', replacement: '$1([\w-]+)', subject: $path);
    }

    /**
     * Returns the number of request URI segments matched by the controller prefix, or `-1` when it does not match.
     *
     * @param ReflectionClass $reflectionController
     * @param Request $request
     * @return int
     */
    private function getControllerMatchScore(ReflectionClass $reflectionController, Request $request): int
    {
        $bestScore = -1;

        foreach ($this->controllerManager->getControllerRouteContexts($reflectionController->getName()) as $context) {
            $bestScore = max(
                $bestScore,
                $this->getControllerCandidateMatchData($context, $request)['matched_segments'] ?? -1,
            );
        }

        return $bestScore;
    }

    /**
     * Determines if the given pattern matches the given path.
     *
     * @param string $pattern The pattern to be matched.
     * @param string $path The path to be matched.
     * @return bool True if the pattern matches the path, false otherwise.
     */
    private function patternMatchesPath(string $pattern, string $path): bool
    {
        $path = preg_replace('/^\//', '', $path);
        $pattern = str_replace('/', '\/?', $pattern);
        $result = preg_match("/^$pattern\/?$/", $path);

        return boolval($result) === true;
    }
}
