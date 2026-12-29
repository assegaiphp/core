<?php

namespace Tests\Unit;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\ControllerManager;
use Assegai\Core\Exceptions\Container\EntryNotFoundException;
use Assegai\Core\Exceptions\Container\ContainerException;
use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Exceptions\Http\NotFoundException;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\ModuleManager;
use Assegai\Core\Runtimes\RuntimeContext;
use Assegai\Core\Routing\Router;
use Mocks\AllRoutesAppModule;
use Mocks\MockController;
use Mocks\ConstrainedRoutingAppModule;
use Mocks\CyclicRoutingAppModule;
use Mocks\CyclicVendorController;
use Mocks\ConstrainedUsersController;
use Mocks\InvalidConstraintAppModule;
use Mocks\LegacyAppModule;
use Mocks\MismatchedConstraintAppModule;
use Mocks\ExactWildcardController;
use Mocks\HostRoutingAppModule;
use Mocks\HostScopedAppModule;
use Mocks\HostScopedConsoleModule;
use Mocks\HostScopedDashboardController;
use Mocks\HostScopedHelpController;
use Mocks\HostScopedSiblingModule;
use Mocks\IdenticalDiamondMountedAppModule;
use Mocks\ImportedHostScopedSiblingAppModule;
use Mocks\ImportOnlyRootAppModule;
use Mocks\LegacyTenantDashboardController;
use Mocks\NestedApiController;
use Mocks\NestedAppModule;
use Mocks\NestedFeaturesController;
use Mocks\NestedRootController;
use Mocks\RequestAwareExportedProviderAppModule;
use Mocks\RequestAwarePipelineAppModule;
use Mocks\RequestAwarePrivateProviderAppModule;
use Mocks\RequestAwareProviderAppModule;
use Mocks\ResponseMetadataAppModule;
use Mocks\RuntimeHostController;
use Mocks\RuntimeHostRoutingAppModule;
use Mocks\ReverseSharedMountedAppModule;
use Mocks\SharedMountedAppModule;
use Mocks\SharedMountedController;
use Mocks\SharedHostMountedAppModule;
use Mocks\SharedHostMountedController;
use Mocks\SharedCycleController;
use Mocks\SharedCyclicMountedAppModule;
use Mocks\UnknownConstraintAppModule;
use Mocks\WildcardControllerAppModule;
use Mocks\WildcardHandlerAppModule;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use stdClass;
use Tests\Support\UnitTester;

class RouterCest
{
  const string VALID_TEST_URI = '/test';
  const string INVALID_TEST_URI = '/invalid';
  private ?Router $router = null;
  private ?MockController $controller = null;
  public function _before(): void
  {
    include dirname(__DIR__, 2) . '/vendor/autoload.php';
    if (! in_array(MockController::class, get_declared_classes()) )
    {
      include dirname(__DIR__, 2) . '/tests/Mocks/MockController.php';
    }

    $_SERVER['REQUEST_URI'] = self::VALID_TEST_URI;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_SCHEME'] = 'http';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_HOST'] = 'localhost';
    $_SERVER['QUERY_STRING'] = '';
    $_GET['path'] = self::VALID_TEST_URI;

    $this->resetRequestSingleton();
    Response::getInstance()->reset();
    header_remove();
    http_response_code(200);
    $this->router = Router::getInstance();
    $this->controller = new MockController();
  }

  public function _after(): void
  {
    $this->resetRequestSingleton();
    Response::getInstance()->reset();
    header_remove();
    http_response_code(200);
    $this->router = null;
  }

  public function testTheGetInstanceMethod(UnitTester $I): void
  {
    $instance = Router::getInstance();
    $I->assertInstanceOf(Router::class, $instance);
  }

  public function testTheGetRequestMethod(UnitTester $I): void
  {
    $request = $this->router->getRequest();
    $I->assertInstanceOf(Request::class, $request);
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   */
  public function testTheGetActivatedControllerMethod(UnitTester $I): void
  {
    $controllerTokensList = $this->buildControllerTokensForRootModule(LegacyAppModule::class);
    $request = $this->makeRequest(self::VALID_TEST_URI);
    $this->controller = $this->router->getActivatedController($request, $controllerTokensList);
    $I->assertInstanceOf(MockController::class, $this->controller);
  }

  public function testTheHandleRequestMethod(UnitTester $I): void
  {
    $I->expectThrowable(HttpException::class, fn() => $this->dispatch('/test/not-a-number', LegacyAppModule::class));

    $result = $this->dispatch('/test/7', LegacyAppModule::class, method: 'PATCH');
    $I->assertSame('This action updates a #7 user', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testNestedModulesResolveToTheClosestMatchingController(UnitTester $I): void
  {
    $controllerTokensList = $this->buildNestedControllerTokens();
    $request = $this->makeRequest('/api/features/1');
    $controller = $this->router->getActivatedController($request, $controllerTokensList);
    $handler = $this->router->getActivatedHandler(
      $this->router->getControllerHandlers($controller),
      $controller,
      $request,
    );

    $I->assertInstanceOf(NestedFeaturesController::class, $controller);
    $I->assertSame('findOne', $handler?->getName());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testNestedHandlersBindRouteParamsWithoutExplicitParamAttributes(UnitTester $I): void
  {
    $controllerTokensList = $this->buildNestedControllerTokens();
    $request = $this->makeRequest('/api/features/1');
    $controller = $this->router->getActivatedController($request, $controllerTokensList);
    $response = $this->router->handleRequest($request, $controller);

    $I->assertInstanceOf(NestedFeaturesController::class, $controller);
    $I->assertSame('feature-1', $response->getBody());
  }


  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testDeepNestedDynamicRoutesResolveToTheClosestController(UnitTester $I): void
  {
    $result = $this->dispatch('/api/v1/workspaces/1/vendors/16/endpoints/5/versions/3', \Mocks\DeepRoutingAppModule::class);

    $I->assertInstanceOf(\Mocks\DeepVersionController::class, $result['controller']);
    $I->assertSame('version-1-16-5-3', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testCyclicModuleImportsDoNotRecurseDuringControllerActivation(UnitTester $I): void
  {
    $result = $this->dispatch('/v1/workspaces/1/vendors/2', CyclicRoutingAppModule::class);

    $I->assertInstanceOf(CyclicVendorController::class, $result['controller']);
    $I->assertSame('vendor-1-2', $result['response']->getBody());
  }

  public function testSharedControllerModuleIsRoutableThroughEveryParent(UnitTester $I): void
  {
    $apiResult = $this->dispatch('/api/shared/1', SharedMountedAppModule::class);
    $controlResult = $this->dispatch('/control/shared/2', SharedMountedAppModule::class);

    $I->assertInstanceOf(SharedMountedController::class, $apiResult['controller']);
    $I->assertSame('shared-1', $apiResult['response']->getBody());
    $I->assertInstanceOf(SharedMountedController::class, $controlResult['controller']);
    $I->assertSame('shared-2', $controlResult['response']->getBody());
  }

  public function testSharedControllerRoutesDoNotDependOnParentImportOrder(UnitTester $I): void
  {
    $apiResult = $this->dispatch('/api/shared/3', ReverseSharedMountedAppModule::class);
    $controlResult = $this->dispatch('/control/shared/4', ReverseSharedMountedAppModule::class);

    $I->assertSame('shared-3', $apiResult['response']->getBody());
    $I->assertSame('shared-4', $controlResult['response']->getBody());
  }

  public function testActivatedSharedControllerInstancesRetainTheirOwnMountContext(UnitTester $I): void
  {
    $controllerTokens = $this->buildControllerTokensForRootModule(SharedMountedAppModule::class);
    $apiRequest = $this->makeRequest('/api/shared/6');
    $apiController = $this->router->getActivatedController($apiRequest, $controllerTokens);
    $controlRequest = $this->makeRequest('/control/shared/7');
    $controlController = $this->router->getActivatedController($controlRequest, $controllerTokens);

    $apiResponse = $this->router->handleRequest($apiRequest, $apiController);
    $controlResponse = $this->router->handleRequest($controlRequest, $controlController);

    $I->assertSame('shared-6', $apiResponse->getBody());
    $I->assertSame('shared-7', $controlResponse->getBody());
  }

  public function testSharedControllerModuleRetainsEachParentHostScope(UnitTester $I): void
  {
    $consoleResult = $this->dispatch('/host-shared', SharedHostMountedAppModule::class, 'console.example.com');
    $controlResult = $this->dispatch('/host-shared', SharedHostMountedAppModule::class, 'control.example.com');

    $I->assertInstanceOf(SharedHostMountedController::class, $consoleResult['controller']);
    $I->assertSame('host-shared', $consoleResult['response']->getBody());
    $I->assertInstanceOf(SharedHostMountedController::class, $controlResult['controller']);
    $I->assertSame('host-shared', $controlResult['response']->getBody());

    $I->expectThrowable(
      NotFoundException::class,
      fn() => $this->dispatch('/host-shared', SharedHostMountedAppModule::class, 'public.example.com'),
    );
  }

  public function testIdenticalDiamondMountsAreDeduplicated(UnitTester $I): void
  {
    $controllerTokens = $this->buildControllerTokensForRootModule(IdenticalDiamondMountedAppModule::class);
    $contexts = ControllerManager::getInstance()->getControllerRouteContexts(SharedMountedController::class);

    $I->assertCount(1, $contexts);
    $I->assertCount(1, array_filter(
      $controllerTokens,
      static fn(ReflectionClass $controller): bool => $controller->getName() === SharedMountedController::class,
    ));

    $request = $this->makeRequest('/shared/5');
    $controller = $this->router->getActivatedController($request, $controllerTokens);
    $response = $this->router->handleRequest($request, $controller);

    $I->assertSame('shared-5', $response->getBody());
  }

  public function testSharedModuleMountsArePreservedAcrossCyclicBranches(UnitTester $I): void
  {
    $parentResult = $this->dispatch(
      '/cycle-parent/cycle-shared',
      SharedCyclicMountedAppModule::class,
    );
    $peerResult = $this->dispatch(
      '/cycle-peer/cycle-shared',
      SharedCyclicMountedAppModule::class,
    );

    $I->assertInstanceOf(SharedCycleController::class, $parentResult['controller']);
    $I->assertSame('cycle-shared', $parentResult['response']->getBody());
    $I->assertInstanceOf(SharedCycleController::class, $peerResult['controller']);
    $I->assertSame('cycle-shared', $peerResult['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testUnconstrainedParameterRoutesStillWork(UnitTester $I): void
  {
    $result = $this->dispatch('/test/12', LegacyAppModule::class);

    $I->assertInstanceOf(MockController::class, $result['controller']);
    $I->assertSame('This action returns a #12 users', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testUnconstrainedParameterRoutesDoNotCaptureTrailingPaths(UnitTester $I): void
  {
    try {
      $this->dispatch('/test/12/extra', LegacyAppModule::class);
      $I->fail('Expected trailing path after a single-segment parameter to be rejected.');
    } catch (NotFoundException $exception) {
      $I->assertStringContainsString('/test/12/extra', $exception->getMessage());
    }
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testLegacyHyphenatedRouteParameterNamesStillWork(UnitTester $I): void
  {
    $result = $this->dispatch('/test/legacy/acme', LegacyAppModule::class);

    $I->assertSame('legacy-tenant-acme', $result['response']->getBody());
    $I->assertSame('acme', $result['request']->getParams()['tenant-id']);
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedIntRoutesMatchNumericSegments(UnitTester $I): void
  {
    $result = $this->dispatch('/users/42', ConstrainedRoutingAppModule::class);

    $I->assertInstanceOf(ConstrainedUsersController::class, $result['controller']);
    $I->assertSame('id-42', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedIntRoutesRejectNonNumericSegments(UnitTester $I): void
  {
    $result = $this->dispatch('/users/andrew', ConstrainedRoutingAppModule::class);

    $I->assertSame('username-andrew', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedSlugRoutesMatchSlugLikeSegments(UnitTester $I): void
  {
    $result = $this->dispatch('/users/andrew-doe', ConstrainedRoutingAppModule::class);

    $I->assertSame('username-andrew-doe', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedUuidRoutesMatchValidUuidSegments(UnitTester $I): void
  {
    $uuid = '550e8400-e29b-41d4-a716-446655440000';
    $result = $this->dispatch("/users/$uuid", ConstrainedRoutingAppModule::class);

    $I->assertSame("uuid-$uuid", $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedUuidRoutesRejectInvalidUuids(UnitTester $I): void
  {
    try {
      $this->dispatch('/tokens/not-a-uuid', ConstrainedRoutingAppModule::class);
      $I->fail('Expected the invalid UUID route to be rejected.');
    } catch (NotFoundException $exception) {
      $I->assertStringContainsString('/tokens/not-a-uuid', $exception->getMessage());
    }
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedAlphaRoutesMatchAlphabeticSegments(UnitTester $I): void
  {
    $result = $this->dispatch('/constraints/alpha/Andrew', ConstrainedRoutingAppModule::class);

    $I->assertSame('alpha-Andrew', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedAlnumRoutesMatchAlphaNumericSegments(UnitTester $I): void
  {
    $result = $this->dispatch('/constraints/alnum/A1B2C3', ConstrainedRoutingAppModule::class);

    $I->assertSame('alnum-A1B2C3', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedHexRoutesMatchHexSegments(UnitTester $I): void
  {
    $result = $this->dispatch('/constraints/hex/deadBEEF', ConstrainedRoutingAppModule::class);

    $I->assertSame('hex-deadBEEF', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedUlidRoutesMatchValidUlids(UnitTester $I): void
  {
    $ulid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    $result = $this->dispatch("/constraints/ulid/$ulid", ConstrainedRoutingAppModule::class);

    $I->assertSame("ulid-$ulid", $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testMixedParametersRemainCompatibleWithConstrainedRoutes(UnitTester $I): void
  {
    $numericResult = $this->dispatch('/constraints/flexible/int/42', ConstrainedRoutingAppModule::class);
    $slugResult = $this->dispatch('/constraints/flexible/slug/andrew-doe', ConstrainedRoutingAppModule::class);

    $I->assertSame('string-42', $numericResult['response']->getBody());
    $I->assertSame('string-andrew-doe', $slugResult['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testAdditionalBuiltinConstraintsRejectInvalidSegments(UnitTester $I): void
  {
    $invalidPaths = [
      '/constraints/alpha/abc123',
      '/constraints/alnum/abc-123',
      '/constraints/hex/not-hex',
      '/constraints/ulid/not-a-valid-ulid',
    ];

    foreach ($invalidPaths as $path) {
      try {
        $this->dispatch($path, ConstrainedRoutingAppModule::class);
        $I->fail("Expected the invalid constrained route '$path' to be rejected.");
      } catch (NotFoundException $exception) {
        $I->assertStringContainsString($path, $exception->getMessage());
      }
    }
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testAmbiguousRoutesResolveByConstraints(UnitTester $I): void
  {
    $numericResult = $this->dispatch('/users/42', ConstrainedRoutingAppModule::class);
    $slugResult = $this->dispatch('/users/andrew', ConstrainedRoutingAppModule::class);

    $I->assertSame('id-42', $numericResult['response']->getBody());
    $I->assertSame('username-andrew', $slugResult['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testStaticRoutePrecedenceStillWinsOverDynamicRoutes(UnitTester $I): void
  {
    $result = $this->dispatch('/users/me', ConstrainedRoutingAppModule::class);

    $I->assertSame('me', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testExactHandlersBeatWildcardHandlersAtTheBasePath(UnitTester $I): void
  {
    $baseResult = $this->dispatch('/handler-wildcards', WildcardHandlerAppModule::class);
    $nestedResult = $this->dispatch('/handler-wildcards/anything/here', WildcardHandlerAppModule::class);

    $I->assertSame('exact-handler', $baseResult['response']->getBody());
    $I->assertSame('wildcard-handler:anything/here', $nestedResult['response']->getBody());
    $I->assertSame('anything/here', $nestedResult['request']->getParams()['*']);
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testExactControllersBeatWildcardControllersAtTheBasePath(UnitTester $I): void
  {
    $baseResult = $this->dispatch('/controller-wildcards', WildcardControllerAppModule::class);

    $I->assertInstanceOf(ExactWildcardController::class, $baseResult['controller']);
    $I->assertSame('exact-controller', $baseResult['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testInvalidConstraintSyntaxFailsClearly(UnitTester $I): void
  {
    try {
      $this->dispatch('/broken/42', InvalidConstraintAppModule::class);
      $I->fail('Expected invalid constrained route syntax to throw an exception.');
    } catch (HttpException $exception) {
      $I->assertStringContainsString("Invalid constrained route segment", $exception->getMessage());
    }
  }

  /**
   * @throws ReflectionException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testUnknownConstraintsFailClearly(UnitTester $I): void
  {
    try {
      $this->dispatch('/unknown-constraint/42', UnknownConstraintAppModule::class);
      $I->fail('Expected an unknown route constraint to throw an exception.');
    } catch (HttpException $exception) {
      $I->assertStringContainsString("Unknown route constraint 'money'", $exception->getMessage());
    }
  }

  /**
   * @throws ReflectionException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstraintTypeMismatchesFailClearly(UnitTester $I): void
  {
    try {
      $this->dispatch('/strict/42', MismatchedConstraintAppModule::class);
      $I->fail('Expected a constrained route type mismatch to throw an exception.');
    } catch (HttpException $exception) {
      $I->assertStringContainsString("conflicts with declared PHP type 'string'", $exception->getMessage());
    }
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testNestedModulesFallBackToTheLastMatchedAncestorController(UnitTester $I): void
  {
    $controllerTokensList = $this->buildNestedControllerTokens();
    $request = $this->makeRequest('/api/unknown');
    $controller = $this->router->getActivatedController($request, $controllerTokensList);

    $I->assertInstanceOf(NestedApiController::class, $controller);
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testUnknownRootPathsFallBackToTheRootController(UnitTester $I): void
  {
    $controllerTokensList = $this->buildNestedControllerTokens();
    $request = $this->makeRequest('/unknown');
    $controller = $this->router->getActivatedController($request, $controllerTokensList);

    $I->assertInstanceOf(NestedRootController::class, $controller);
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testImportOnlyRootModulesCanStillResolveControllersFromImportedModules(UnitTester $I): void
  {
    $result = $this->dispatch('/response-metadata/headers', ImportOnlyRootAppModule::class);

    $I->assertSame('headers', $result['response']->getBody());
    $I->assertSame('1', $result['response']->getHeader('X-Export-Version'));
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testExactHostControllersBeatDynamicAndGenericControllers(UnitTester $I): void
  {
    $result = $this->dispatch('/dashboard', HostRoutingAppModule::class, 'admin.example.com');

    $I->assertSame('admin-dashboard', $result['response']->getBody());
    $I->assertSame([], $result['request']->getHostParams());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testDynamicHostControllersCaptureSubdomainTokens(UnitTester $I): void
  {
    $result = $this->dispatch('/dashboard', HostRoutingAppModule::class, 'acme.example.com');

    $I->assertSame('tenant-acme', $result['response']->getBody());
    $I->assertSame('acme', $result['request']->getHostParams()['account']);
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testDynamicHostControllersPreserveLegacyHyphenatedHostParamNames(UnitTester $I): void
  {
    $result = $this->dispatch('/legacy-dashboard', HostRoutingAppModule::class, 'acme.example.com');

    $I->assertInstanceOf(LegacyTenantDashboardController::class, $result['controller']);
    $I->assertSame('legacy-tenant-acme', $result['response']->getBody());
    $I->assertSame('acme', $result['request']->getHostParams()['tenant-id']);
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedHostParamsAndWildcardParamsCanDriveRuntimeRoutes(UnitTester $I): void
  {
    $result = $this->dispatch('/me/media', RuntimeHostRoutingAppModule::class, 'x.runtime.localhost:4032');

    $I->assertInstanceOf(RuntimeHostController::class, $result['controller']);
    $I->assertSame('runtime-x:me/media', $result['response']->getBody());
    $I->assertSame('x', $result['request']->getHostParams()['vendor_runtime_slug']);
    $I->assertSame('me/media', $result['request']->getParams()['*']);
  }

  /**
   * @throws ReflectionException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testConstrainedHostParamsRejectInvalidHostLabels(UnitTester $I): void
  {
    try {
      $this->dispatch('/me/media', RuntimeHostRoutingAppModule::class, '1.runtime.localhost');
      $I->fail('Expected invalid constrained host label to be rejected.');
    } catch (NotFoundException $exception) {
      $I->assertStringContainsString('/me/media', $exception->getMessage());
    }
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testRuntimeWildcardFallbackStillHandlesRootRuntimeRequests(UnitTester $I): void
  {
    $result = $this->dispatch('/', RuntimeHostRoutingAppModule::class, 'x.runtime.localhost');

    $I->assertSame('runtime-x:', $result['response']->getBody());
    $I->assertSame('x', $result['request']->getHostParams()['vendor_runtime_slug']);
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testGenericControllersStillHandleRequestsWhenNoHostPatternMatches(UnitTester $I): void
  {
    $result = $this->dispatch('/dashboard', HostRoutingAppModule::class, 'example.com');

    $I->assertSame('public-dashboard', $result['response']->getBody());
    $I->assertSame([], $result['request']->getHostParams());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testControllerHostsDoNotScopeHostlessSiblingControllers(UnitTester $I): void
  {
    $healthResult = $this->dispatch('/health', HostScopedSiblingModule::class, 'localhost');
    $adminResult = $this->dispatch('/admin', HostScopedSiblingModule::class, 'admin.example.com');

    $I->assertSame('sibling-health', $healthResult['response']->getBody());
    $I->assertSame('sibling-admin', $adminResult['response']->getBody());

    try {
      $this->dispatch('/admin', HostScopedSiblingModule::class, 'localhost');
      $I->fail('Expected host-scoped controller to reject unmatched hosts.');
    } catch (NotFoundException $exception) {
      $I->assertStringContainsString('/admin', $exception->getMessage());
    }
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testFirstControllerHostDoesNotGateImportedSiblingControllers(UnitTester $I): void
  {
    $healthResult = $this->dispatch('/health', ImportedHostScopedSiblingAppModule::class, 'localhost');
    $adminResult = $this->dispatch('/', ImportedHostScopedSiblingAppModule::class, 'admin.example.com');

    $I->assertSame('imported-sibling-health', $healthResult['response']->getBody());
    $I->assertSame('imported-sibling-admin', $adminResult['response']->getBody());

    try {
      $this->dispatch('/', ImportedHostScopedSiblingAppModule::class, 'localhost');
      $I->fail('Expected the imported host-scoped controller to reject unmatched hosts.');
    } catch (NotFoundException $exception) {
      $I->assertStringContainsString('/', $exception->getMessage());
    }
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testImportedControllersInheritParentModuleHostScope(UnitTester $I): void
  {
    try {
      $this->dispatch('/help', HostScopedConsoleModule::class, 'localhost');
      $I->fail('Expected inherited host-scoped route to reject the base host.');
    } catch (NotFoundException $exception) {
      $I->assertStringContainsString('/help', $exception->getMessage());
    }

    $consoleResult = $this->dispatch('/help', HostScopedConsoleModule::class, 'console.localhost');
    $adminResult = $this->dispatch('/help', HostScopedConsoleModule::class, 'admin.localhost');

    $I->assertInstanceOf(HostScopedHelpController::class, $consoleResult['controller']);
    $I->assertSame('host-scoped-help', $consoleResult['response']->getBody());
    $I->assertSame('host-scoped-help', $adminResult['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testHostScopedImportedControllersBeatHostlessRootFallback(UnitTester $I): void
  {
    $result = $this->dispatch('/dashboard', HostScopedAppModule::class, 'console.localhost');

    $I->assertInstanceOf(HostScopedDashboardController::class, $result['controller']);
    $I->assertSame('host-scoped-dashboard', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testControllersCanMatchAgainstMultipleHosts(UnitTester $I): void
  {
    $result = $this->dispatch('/reports', HostRoutingAppModule::class, 'support.example.com');

    $I->assertSame('reports-dashboard', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testPostHandlersDefaultToCreatedStatus(UnitTester $I): void
  {
    $result = $this->dispatch('/test', LegacyAppModule::class, 'localhost', 'POST');

    $I->assertSame(201, $result['response']->getStatusCode());
    $I->assertSame('create', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testAllHandlersMatchMultipleMethodsWithoutGlobalStatusSideEffects(UnitTester $I): void
  {
    $getResult = $this->dispatch('/all-routes', AllRoutesAppModule::class, 'localhost', 'GET');
    $postResult = $this->dispatch('/all-routes', AllRoutesAppModule::class, 'localhost', 'POST');

    $I->assertSame('all-routes', $getResult['response']->getBody());
    $I->assertSame('all-routes', $postResult['response']->getBody());
    $I->assertSame(200, $getResult['response']->getStatusCode());
    $I->assertSame(201, $postResult['response']->getStatusCode());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testHttpCodeOverridesVerbDefaultsRegardlessOfAttributeOrder(UnitTester $I): void
  {
    $before = $this->dispatch('/response-metadata/accepted-before', ResponseMetadataAppModule::class);
    $after = $this->dispatch('/response-metadata/accepted-after', ResponseMetadataAppModule::class);

    $I->assertSame(202, $before['response']->getStatusCode());
    $I->assertSame(202, $after['response']->getStatusCode());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testResponseStatusAttributesAreApplied(UnitTester $I): void
  {
    $result = $this->dispatch('/response-metadata/no-content', ResponseMetadataAppModule::class);

    $I->assertSame(204, $result['response']->getStatusCode());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testHeaderAttributesAreQueuedForTheActivatedRoute(UnitTester $I): void
  {
    $result = $this->dispatch('/response-metadata/headers', ResponseMetadataAppModule::class);

    $I->assertSame('1', $result['response']->getHeader('X-Export-Version'));
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testNonRoutingAttributesDoNotBreakHandlerPathResolution(UnitTester $I): void
  {
    $result = $this->dispatch('/response-metadata/header-first', ResponseMetadataAppModule::class);

    $I->assertSame('header-first', $result['response']->getBody());
    $I->assertSame('yes', $result['response']->getHeader('X-First'));
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testHandlerCodeCanOverrideRouteLevelStatus(UnitTester $I): void
  {
    $result = $this->dispatch('/response-metadata/manual-status', ResponseMetadataAppModule::class);

    $I->assertSame(418, $result['response']->getStatusCode());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testHandlerCodeCanOverrideRouteLevelHeaders(UnitTester $I): void
  {
    $result = $this->dispatch('/response-metadata/manual-header', ResponseMetadataAppModule::class);

    $I->assertSame('handler', $result['response']->getHeader('X-Route'));
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testRedirectAttributesQueueLocationHeaders(UnitTester $I): void
  {
    $result = $this->dispatch('/response-metadata/redirect', ResponseMetadataAppModule::class);

    $I->assertTrue($result['response']->isRedirect());
    $I->assertSame('/sign-in', $result['response']->getRedirectUrl());
    $I->assertSame('/sign-in', $result['response']->getHeader('Location'));
    $I->assertSame(302, $result['response']->getStatusCode());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testHandlerCodeCanOverrideRouteLevelRedirects(UnitTester $I): void
  {
    $result = $this->dispatch('/response-metadata/manual-redirect', ResponseMetadataAppModule::class);

    $I->assertTrue($result['response']->isRedirect());
    $I->assertSame('/manual-target', $result['response']->getRedirectUrl());
    $I->assertSame(303, $result['response']->getStatusCode());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testClassStringGuardsAndInterceptorsResolveThroughRequestScope(UnitTester $I): void
  {
    $result = $this->dispatch('/pipeline/request-aware', RequestAwarePipelineAppModule::class);

    $I->assertSame('request-aware', $result['response']->getBody());
    $I->assertSame('pipeline/request-aware', $result['response']->getHeader('X-Request-Path'));
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testControllersCanInjectProvidersDeclaredInTheSameModule(UnitTester $I): void
  {
    $result = $this->dispatch('/provider-pipeline/testing', RequestAwareProviderAppModule::class);

    $I->assertSame('provider-pipeline/testing', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testControllersCanInjectProvidersExportedByImportedModules(UnitTester $I): void
  {
    $result = $this->dispatch('/exported-provider-pipeline/testing', RequestAwareExportedProviderAppModule::class);

    $I->assertSame('exported-provider-pipeline/testing', $result['response']->getBody());
  }

  /**
   * @throws ReflectionException
   * @throws NotFoundException
   * @throws HttpException
   * @throws ContainerException
   * @throws EntryNotFoundException
   */
  public function testControllersCannotInjectProvidersThatImportedModulesDoNotExport(UnitTester $I): void
  {
    $I->expectThrowable(ContainerException::class, fn() => $this->dispatch('/private-provider-pipeline/testing', RequestAwarePrivateProviderAppModule::class));
  }

  /**
   * @return array<string, ReflectionClass>
   * @throws EntryNotFoundException
   * @throws HttpException
   */
  private function buildNestedControllerTokens(): array
  {
    return $this->buildControllerTokensForRootModule(NestedAppModule::class);
  }

  /**
   * @throws ReflectionException
   */
  private function makeRequest(string $path, string $host = 'localhost', string $method = 'GET'): Request
  {
    RuntimeContext::flush();
    $_GET['path'] = $path;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $path;
    $_SERVER['HTTP_HOST'] = $host;
    $_SERVER['REMOTE_HOST'] = $host;
    unset($_SERVER['HTTP_X_FORWARDED_HOST']);
    $this->resetRequestSingleton();

    return $this->router->getRequest();
  }

  /**
   * @throws ReflectionException
   */
  private function resetRequestSingleton(): void
  {
    $requestInstanceProperty = new ReflectionProperty(Request::class, 'instance');
    $requestInstanceProperty->setValue(null, null);
  }

  /**
   * @param class-string $rootModuleClass
   * @return array<string, ReflectionClass>
   * @throws EntryNotFoundException
   * @throws HttpException
   */
  private function buildControllerTokensForRootModule(string $rootModuleClass): array
  {
    $moduleManager = ModuleManager::getInstance();
    $controllerManager = ControllerManager::getInstance();

    $moduleManager->setRootModuleClass($rootModuleClass);
    $moduleManager->buildModuleTokensList($rootModuleClass);

    return $controllerManager->buildControllerTokensList($moduleManager->getModuleTokens());
  }

  /**
   * @param string $path
   * @param class-string $rootModuleClass
   * @return array{controller: object, request: Request, response: mixed}
   * @throws ContainerException
   * @throws EntryNotFoundException
   * @throws HttpException
   * @throws NotFoundException
   * @throws ReflectionException
   */
  private function dispatch(
    string $path,
    string $rootModuleClass,
    string $host = 'localhost',
    string $method = 'GET',
  ): array
  {
    $controllerTokensList = $this->buildControllerTokensForRootModule($rootModuleClass);
    $request = $this->makeRequest($path, $host, $method);
    $controller = $this->router->getActivatedController($request, $controllerTokensList);
    $response = $this->router->handleRequest($request, $controller);

    return ['controller' => $controller, 'request' => $request, 'response' => $response];
  }
}
