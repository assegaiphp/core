<?php

namespace Tests\GuardRouting;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\Http\Post;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\Attributes\SkipGuards;
use Assegai\Core\Attributes\UseGuards;
use Assegai\Core\Consumers\GuardsConsumer;
use Assegai\Core\ControllerManager;
use Assegai\Core\Exceptions\ConfigurationException;
use Assegai\Core\Exceptions\GuardException;
use Assegai\Core\Exceptions\Http\ForbiddenException;
use Assegai\Core\Exceptions\Http\NotFoundException;
use Assegai\Core\Exceptions\Http\UnauthorizedException;
use Assegai\Core\ExecutionContext;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Requests\RuntimeRequestContext;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\ICanActivate;
use Assegai\Core\Interfaces\IExecutionContext;
use Assegai\Core\Interfaces\IOnGuard;
use Assegai\Core\ModuleManager;
use Assegai\Core\Routing\Router;
use Assegai\Core\Runtimes\RuntimeContext;
use Tests\Support\UnitTester;

final class LoginRequired extends UnauthorizedException {}

#[Injectable]
final class Access
{
  public bool $signedIn = false;
  public bool $passwordChangeRequired = false;
  public bool $canEdit = false;
  public array $calls = [];
}

#[Injectable]
final readonly class SignInGuard implements ICanActivate
{
  public function __construct(private Access $access, private Request $request) {}

  public function canActivate(IExecutionContext $context): bool
  {
    $this->access->calls[] = [$context->getClass(), $context->getHandler()->getName(), $this->request->getPath()];
    return $this->access->signedIn && !$this->access->passwordChangeRequired;
  }
}

#[Injectable]
final readonly class PasswordChangeGuard implements ICanActivate
{
  public function __construct(private Access $access) {}

  public function canActivate(IExecutionContext $context): bool
  {
    $this->access->calls[] = 'password';
    return $this->access->signedIn && $this->access->passwordChangeRequired;
  }
}

#[Injectable]
final readonly class EditorGuard implements ICanActivate
{
  public function __construct(private Access $access) {}

  public function canActivate(IExecutionContext $context): bool
  {
    $this->access->calls[] = 'editor';
    return $this->access->canEdit;
  }
}

final readonly class PolicyGuard implements ICanActivate
{
  public function __construct(private bool $allowed = false) {}

  public function canActivate(IExecutionContext $context): bool
  {
    return $this->allowed;
  }
}

#[Controller('reports')]
final class ReportsController
{
  #[Get]
  public function index(): string
  {
    return 'report';
  }

  #[Post('edit')]
  #[UseGuards(EditorGuard::class)]
  public function edit(): string
  {
    return 'edited';
  }
}

#[Module(controllers: [ReportsController::class])]
final class ReportsModule {}

#[Module(imports: [ReportsModule::class])]
final class NestedModule {}

#[Controller('/', host: 'admin.example.test')]
final class AdminController
{
  #[Get]
  public function index(): string
  {
    return 'dashboard';
  }

  #[Get('login')]
  #[SkipGuards(SignInGuard::class)]
  public function login(): string
  {
    return 'login';
  }

  #[Post('login')]
  #[SkipGuards(SignInGuard::class)]
  public function authenticate(): string
  {
    return 'authenticate';
  }

  #[Post('change-password')]
  #[SkipGuards(SignInGuard::class)]
  #[UseGuards(PasswordChangeGuard::class)]
  public function changePassword(): string
  {
    return 'updated';
  }
}

#[Module(controllers: [AdminController::class], imports: [NestedModule::class])]
#[UseGuards(SignInGuard::class, LoginRequired::class)]
final class AdminModule {}

#[Controller('/', host: 'www.example.test')]
final class PublicController {}

#[Module(controllers: [PublicController::class], imports: [NestedModule::class])]
final class PublicModule {}

#[Module(imports: [PublicModule::class, AdminModule::class])]
final class SiteModule {}

#[Module(imports: [AdminModule::class, PublicModule::class])]
final class ReversedSiteModule {}

#[Controller('private')]
#[UseGuards(SignInGuard::class, LoginRequired::class)]
final class PrivateController
{
  #[Get('login')]
  #[SkipGuards(SignInGuard::class)]
  public function login(): string
  {
    return 'login';
  }
}

#[Controller('local')]
#[UseGuards(SignInGuard::class, cascade: false)]
final class LocalController
{
  #[Get]
  public function index(): string
  {
    return 'local';
  }
}

#[Module(controllers: [PrivateController::class], imports: [NestedModule::class])]
final class PrivateModule {}

#[Module(controllers: [LocalController::class], imports: [NestedModule::class])]
final class LocalModule {}

#[Module(imports: [PrivateModule::class, LocalModule::class])]
final class PathsModule {}

#[Module(imports: [NestedModule::class])]
#[UseGuards(SignInGuard::class)]
final class ProtectedBranch {}

#[Module(imports: [ProtectedBranch::class, NestedModule::class])]
final class AmbiguousModule {}

#[Controller('/', host: ['admin.example.test', 'manage.example.test'])]
final class ManagementController {}

#[Module(controllers: [ManagementController::class], imports: [NestedModule::class])]
final class ManagementModule {}

#[Module(imports: [AdminModule::class, ManagementModule::class])]
final class OverlappingHostsModule {}

#[Controller('summary', host: 'admin.example.test')]
#[SkipGuards(SignInGuard::class)]
#[UseGuards(EditorGuard::class)]
final class SummaryController
{
  #[Get]
  public function index(): string
  {
    return 'summary';
  }
}

#[Module(controllers: [AdminController::class, SummaryController::class], imports: [NestedModule::class])]
#[UseGuards(SignInGuard::class, LoginRequired::class, cascade: false)]
final class LocalGuardModule {}

#[Module(imports: [LocalModule::class])]
#[UseGuards(EditorGuard::class)]
final class OuterGuardModule {}

#[Controller('callback')]
#[UseGuards(SignInGuard::class, LoginRequired::class)]
final class CallbackController implements IOnGuard
{
  public static bool $called = false;

  public function onGuard(IExecutionContext $context): void
  {
    self::$called = true;
  }

  #[Get]
  public function index(): never
  {
    throw new \LogicException('A denied handler must never run.');
  }
}

#[Module(controllers: [CallbackController::class])]
final class CallbackModule {}

final class GuardRoutingCest
{
  private Router $router;
  private ControllerManager $controllers;
  private ModuleManager $modules;
  private Access $access;

  public function _before(): void
  {
    RuntimeContext::flush();
    $injector = Injector::createFresh();
    $this->access = new Access();
    $injector->add(Access::class, $this->access);
    $this->modules = ModuleManager::createFresh($injector);
    $this->controllers = ControllerManager::createFresh($this->modules);
    $this->router = Router::createFresh($injector, $this->controllers, $this->modules);
  }

  public function _after(): void
  {
    RuntimeContext::flush();
    Request::setInstance(null);
    Response::setInstance(null);
  }

  public function testGuardFollowsOnlyTheSelectedMountAcrossRequests(UnitTester $I): void
  {
    foreach ([SiteModule::class, ReversedSiteModule::class] as $root) {
      $this->mount($root);
      $this->access->calls = [];
      $I->assertSame('report', $this->dispatch('/reports', 'www.example.test'));
      $I->assertSame([], $this->access->calls);
      $I->expectThrowable(LoginRequired::class, fn() => $this->dispatch('/reports'));
      $I->assertSame('report', $this->dispatch('/reports', 'www.example.test'));
      $I->assertSame([[ReportsController::class, 'index', '/reports']], $this->access->calls);
    }
  }

  public function testExemptionIsLocalAndCannotCancelTheHandlerGuard(UnitTester $I): void
  {
    $this->mount(SiteModule::class);
    $I->expectThrowable(LoginRequired::class, fn() => $this->dispatch('/'));
    $I->assertSame('login', $this->dispatch('/login'));
    $I->assertSame('authenticate', $this->dispatch('/login', method: 'POST'));
    $I->expectThrowable(NotFoundException::class, fn() => $this->dispatch('/reports/login'));
    $I->expectThrowable(NotFoundException::class, fn() => $this->dispatch('/login', 'www.example.test'));
    $I->expectThrowable(ForbiddenException::class, fn() => $this->dispatch('/change-password', method: 'POST'));
    $I->assertSame([[AdminController::class, 'index', '/'], 'password'], $this->access->calls);
    $this->access->signedIn = true;
    $this->access->passwordChangeRequired = true;
    $I->assertSame('updated', $this->dispatch('/change-password', method: 'POST'));
    $I->expectThrowable(LoginRequired::class, fn() => $this->dispatch('/reports'));
    $this->access->passwordChangeRequired = false;
    $I->assertSame('report', $this->dispatch('/reports'));
  }

  public function testAncestorDenialStopsLocalRoleChecksAndRefreshesRequestDependencies(UnitTester $I): void
  {
    $this->mount(SiteModule::class);
    $I->expectThrowable(LoginRequired::class, fn() => $this->dispatch('/reports/edit', method: 'POST'));
    $I->assertSame([[ReportsController::class, 'edit', '/reports/edit']], $this->access->calls);
    $this->access->signedIn = true;
    $I->assertSame('dashboard', $this->dispatch('/'));
    $I->assertSame([AdminController::class, 'index', '/'], $this->access->calls[1]);
    $I->expectThrowable(ForbiddenException::class, fn() => $this->dispatch('/reports/edit', method: 'POST'));
    $this->access->canEdit = true;
    $I->assertSame('edited', $this->dispatch('/reports/edit', method: 'POST'));
  }

  public function testMountingControllerCascadesUnlessExplicitlyDisabled(UnitTester $I): void
  {
    $this->mount(PathsModule::class);
    $I->expectThrowable(LoginRequired::class, fn() => $this->dispatch('/private/reports'));
    $I->assertSame('login', $this->dispatch('/private/login'));
    $I->expectThrowable(ForbiddenException::class, fn() => $this->dispatch('/local'));
    $I->assertSame('report', $this->dispatch('/local/reports'));
  }

  public function testIndistinguishableMountsCannotSilentlySelectOnePolicy(UnitTester $I): void
  {
    $I->expectThrowable(ConfigurationException::class, fn() => $this->mount(AmbiguousModule::class));
  }

  public function testOnlyTheOverlappingHostIsAmbiguous(UnitTester $I): void
  {
    $this->mount(OverlappingHostsModule::class);
    $I->assertSame('report', $this->dispatch('/reports', 'manage.example.test'));
    $I->expectThrowable(ConfigurationException::class, fn() => $this->dispatch('/reports'));
  }

  public function testModuleOptOutProtectsItsOwnControllersAndPreservesTheirLocalGuards(UnitTester $I): void
  {
    $this->mount(LocalGuardModule::class);
    $I->expectThrowable(LoginRequired::class, fn() => $this->dispatch('/'));
    $I->expectThrowable(ForbiddenException::class, fn() => $this->dispatch('/summary'));
    $I->assertSame('report', $this->dispatch('/reports'));
    $this->access->canEdit = true;
    $I->assertSame('summary', $this->dispatch('/summary'));
  }

  public function testDisablingCascadeForOneDeclarationKeepsOuterPolicies(UnitTester $I): void
  {
    $this->mount(OuterGuardModule::class);
    $I->expectThrowable(ForbiddenException::class, fn() => $this->dispatch('/local/reports'));
    $I->assertSame(['editor'], $this->access->calls);
    $this->access->canEdit = true;
    $I->assertSame('report', $this->dispatch('/local/reports'));
    $I->expectThrowable(ForbiddenException::class, fn() => $this->dispatch('/local'));
  }

  public function testNamedExemptionPreservesOtherGuardsInTheSameGlobalRegistration(UnitTester $I): void
  {
    $this->mount(SiteModule::class);
    $this->router->addGlobalGuards(new UseGuards([new EditorGuard($this->access), SignInGuard::class]));
    $I->expectThrowable(ForbiddenException::class, fn() => $this->dispatch('/login'));
    $this->access->canEdit = true;
    $I->assertSame('login', $this->dispatch('/login'));
    $I->assertSame(['editor', 'editor'], $this->access->calls);
    $I->expectThrowable(ForbiddenException::class, fn() => $this->dispatch('/reports', 'www.example.test'));
  }

  public function testGuardDenialStopsBeforeResolvingLaterGuards(UnitTester $I): void
  {
    $consumer = GuardsConsumer::getInstance();
    $context = new ExecutionContext(AdminController::class, new \ReflectionMethod(AdminController::class, 'index'));
    $I->assertFalse($consumer->canActivate([[new EditorGuard($this->access)], 'UnregisteredGuard'], $context));
    $I->assertSame(['editor'], $this->access->calls);
  }

  public function testDirectDispatchAndReusingAControllerCannotBypassTheSelectedMount(UnitTester $I): void
  {
    $this->mount(SiteModule::class);
    $public = $this->request('/reports', 'www.example.test');
    $controller = $this->router->getActivatedController($public, $this->controllers->getControllerTokenList());
    $admin = $this->request('/reports', 'admin.example.test');
    $I->expectThrowable(NotFoundException::class, fn() => $this->router->handleRequest($admin, $controller));
    $I->expectThrowable(LoginRequired::class, fn() => $this->router->handleRequest($admin, new ReportsController()));
  }

  public function testDirectDispatchBuildsTheRegisteredModuleGraphBeforeCheckingTheBranch(UnitTester $I): void
  {
    $this->modules->setRootModuleClass(SiteModule::class);
    $this->modules->buildModuleTokensList(SiteModule::class);
    $request = $this->request('/reports', 'admin.example.test');
    $I->expectThrowable(LoginRequired::class, fn() => $this->router->handleRequest($request, new ReportsController()));
  }

  public function testGuardResolutionBelongsToTheSelectedApplication(UnitTester $I): void
  {
    $this->mount(SiteModule::class);
    $other = new Access();
    $other->signedIn = true;
    Injector::createFresh()->add(Access::class, $other);
    $I->expectThrowable(LoginRequired::class, fn() => $this->dispatch('/reports'));
    $I->assertSame([], $other->calls);
    $I->assertCount(1, $this->access->calls);
  }

  public function testPlainGuardHonoursTheActiveRequestBindingOnlyWithinItsScope(UnitTester $I): void
  {
    $consumer = GuardsConsumer::getInstance();
    $context = new ExecutionContext(AdminController::class, new \ReflectionMethod(AdminController::class, 'index'));
    $I->assertFalse($consumer->canActivate([PolicyGuard::class], $context));
    RuntimeContext::set(PolicyGuard::class, new PolicyGuard(true));
    $I->assertTrue($consumer->canActivate([PolicyGuard::class], $context));
    RuntimeContext::forget(PolicyGuard::class);
    $I->assertFalse($consumer->canActivate([PolicyGuard::class], $context));
  }

  public function testMisconfiguredExemptionsAndDenialTypesFailClosed(UnitTester $I): void
  {
    $I->expectThrowable(ConfigurationException::class, fn() => new SkipGuards([]));
    $I->expectThrowable(ConfigurationException::class, fn() => new SkipGuards(''));
    $I->expectThrowable(GuardException::class, fn() => new UseGuards(SignInGuard::class, \stdClass::class));
    $I->expectThrowable(GuardException::class, fn() => new UseGuards(SignInGuard::class, ConfigurationException::class));
  }

  public function testReturningFromDeniedGuardHookCannotRunTheHandler(UnitTester $I): void
  {
    $this->mount(CallbackModule::class);
    CallbackController::$called = false;
    $I->expectThrowable(LoginRequired::class, fn() => $this->dispatch('/callback'));
    $I->assertTrue(CallbackController::$called);
  }

  private function mount(string $module): void
  {
    $this->modules->setRootModuleClass($module);
    $this->modules->buildModuleTokensList($module);
    $this->controllers->buildControllerTokensList($this->modules->getModuleTokens());
  }

  private function dispatch(string $path, string $host = 'admin.example.test', string $method = 'GET'): mixed
  {
    $request = $this->request($path, $host, $method);
    $controller = $this->router->getActivatedController($request, $this->controllers->getControllerTokenList());
    return $this->router->handleRequest($request, $controller)->getBody();
  }

  private function request(string $path, string $host, string $method = 'GET'): Request
  {
    RuntimeContext::flush();
    $this->router->resetRequestState();
    $request = Request::createFromRuntimeContext(new RuntimeRequestContext(server: [
      'REQUEST_METHOD' => $method,
      'REQUEST_URI' => $path,
      'HTTP_HOST' => $host,
      'REQUEST_SCHEME' => 'https',
      'QUERY_STRING' => '',
    ]));
    RuntimeContext::set(Request::class, $request);
    RuntimeContext::set(Response::class, Response::create());
    return $request;
  }
}
