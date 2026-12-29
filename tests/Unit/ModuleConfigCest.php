<?php

namespace Tests\Unit;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\ControllerManager;
use Assegai\Core\Enumerations\Scope;
use Assegai\Core\Exceptions\ConfigurationException;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Requests\RuntimeRequestContext;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\ConfiguresInjectorInterface;
use Assegai\Core\Interfaces\ParameterResolverInterface;
use Assegai\Core\ModuleManager;
use Assegai\Core\Routing\Router;
use Assegai\Core\Runtimes\RuntimeContext;
use Attribute;
use ErrorException;
use ReflectionParameter;
use RuntimeException;
use Tests\Support\UnitTester;

final class ModuleConfigCest
{
  public function _after(): void
  {
    RuntimeContext::flush();
    $injector = Injector::createFresh();
    $modules = ModuleManager::createFresh($injector);
    Router::createFresh($injector, ControllerManager::createFresh($modules), $modules);
  }

  public function testProviderOwnerLookupHandlesUnregisteredDependencies(UnitTester $I): void
  {
    [$modules] = $this->buildGraph(ShopModule::class);

    set_error_handler(static function (int $severity, string $message): never {
      throw new ErrorException($message, 0, $severity);
    }, E_DEPRECATED);

    try {
      $owner = $modules->getProviderOwnerModule(Injector::class);
    } finally {
      restore_error_handler();
    }

    $I->assertNull($owner);
    $I->assertSame(ShopModule::class, $modules->getProviderOwnerModule(StoreService::class));
    $I->assertSame(AdminConfigModule::class, $modules->getProviderOwnerModule(AdminService::class));
  }

  public function testProvidersReadTheirOwnModuleInEitherImportOrder(UnitTester $I): void
  {
    foreach ([ShopModule::class, ReversedShopModule::class] as $root) {
      [$modules, $injector] = $this->buildGraph($root);
      $modules->buildProviderTokensList();
      $I->assertSame('store', $modules->getConfig('data_source'));
      $I->assertSame('store', $injector->resolve(StoreService::class)->source->name);
      $I->assertSame('store', $injector->resolve(CatalogService::class)->source->name);
      $I->assertSame('local', $injector->resolve(AdminService::class)->source->name);
      $I->assertSame('local', $injector->resolve(AuditService::class)->source->name);
      $I->assertSame('store', $injector->resolve(StoreService::class)->admin->source->inherited);
      $I->assertNull($modules->getConfig('private'));
    }
  }

  public function testAProviderKeepsItsOwnContextAcrossNestedDependenciesAndErrors(UnitTester $I): void
  {
    [$modules, $injector] = $this->buildGraph(ShopModule::class);
    $I->expectThrowable(RuntimeException::class, fn() => $injector->resolve(FailingAdminService::class));
    $I->assertSame('store', $modules->getConfig('data_source'));
    $I->assertSame('local', $injector->resolve(AuditService::class)->source->name);
    $I->assertSame('store', $injector->resolve(StoreService::class)->source->name);
  }

  public function testSharedModulesRequireAgreementAlongEveryImportPath(UnitTester $I): void
  {
    foreach ([SharedShopModule::class, ReversedSharedShopModule::class] as $root) {
      [$modules, $injector] = $this->buildGraph($root);
      $I->expectThrowable(ConfigurationException::class, fn() => $injector->resolve(AuditService::class));
      $I->assertSame('store', $modules->getConfig('data_source'));
    }

    [, $injector] = $this->buildGraph(AgreeingShopModule::class);
    $I->assertSame('local', $injector->resolve(AuditService::class)->source->name);
  }

  public function testNoChildDefaultLeaksToAParentOrAnUnrelatedSibling(UnitTester $I): void
  {
    [$modules, $injector] = $this->buildGraph(NoDefaultShopModule::class);
    $I->assertNull($modules->getConfig('data_source'));
    $I->assertNull($injector->resolve(CatalogService::class)->source->name);
    $I->assertSame('local', $injector->resolve(AdminService::class)->source->name);
  }

  public function testResolutionUsesTheInjectorsOwnGraphAcrossRequests(UnitTester $I): void
  {
    [, $first] = $this->buildGraph(ShopModule::class);
    [$secondGraph, $second] = $this->buildGraph(OtherShopModule::class);
    for ($request = 0; $request < 2; $request++) {
      RuntimeContext::flush();
      $I->assertSame('local', $first->resolve(AuditService::class)->source->name);
      $I->assertSame($secondGraph, ModuleManager::getInstance());
      RuntimeContext::flush();
      $I->assertSame('other', $second->resolve(AuditService::class)->source->name);
    }
  }

  public function testExplicitSettingsAndCyclesAreResolvedPerKey(UnitTester $I): void
  {
    [$modules] = $this->buildGraph(CyclicShopModule::class);
    $I->assertSame('store', $modules->getConfig('data_source', CyclicChildModule::class));
    $I->assertFalse($modules->getConfig('enabled', CyclicChildModule::class));
    $I->assertNull($modules->getConfig('inherited', CyclicChildModule::class));
    $I->assertNull($modules->getConfig('unknown', CyclicChildModule::class));
    $I->assertSame('root', $modules->getConfig('inherited'));
    $I->expectThrowable(ConfigurationException::class, fn() => $modules->getConfig('data_source', ShopModule::class));
  }

  public function testAProviderDeclaredTwiceCannotSilentlyChooseOneDatabase(UnitTester $I): void
  {
    [$modules, $injector] = $this->buildGraph(DuplicateServiceShopModule::class);
    $I->expectThrowable(ConfigurationException::class, fn() => $injector->resolve(AdminService::class));
    $I->assertSame('store', $modules->getConfig('data_source'));
  }

  public function testExportsWaitForTheGraphAndRegisteredResolvers(UnitTester $I): void
  {
    $injector = Injector::createFresh();
    $modules = ModuleManager::createFresh($injector);
    $modules->buildModuleTokensList(ExtensionShopModule::class);
    $I->assertFalse($injector->has(ExportedConfigService::class));
    $modules->configureInjectorExtensions();
    $modules->buildProviderTokensList();
    $I->assertSame('local', $injector->get(ExportedConfigService::class)->source->name);
    $I->assertSame('local', $injector->get('config-extension-source')->name);
    $I->assertSame('store', $modules->getConfig('data_source'));
  }

  public function testControllerUsesTheModuleMatchedByTheRouter(UnitTester $I): void
  {
    [$modules, $injector] = $this->buildGraph(ShopModule::class);
    $controllers = ControllerManager::createFresh($modules);
    $tokens = $controllers->buildControllerTokensList($modules->getModuleTokens());
    $router = Router::createFresh($injector, $controllers, $modules);
    $request = Request::createFromRuntimeContext(new RuntimeRequestContext(
      server: ['REQUEST_URI' => '/settings', 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost'],
      query: ['path' => '/settings'],
    ));
    $controller = $router->getActivatedController($request, $tokens);
    $I->assertInstanceOf(SettingsController::class, $controller);
    $I->assertSame('local', $controller->source->name);
    $I->assertSame('store', $modules->getConfig('data_source'));
  }

  public function testProviderFactoriesReadTheirDeclaringModule(UnitTester $I): void
  {
    [$modules, $injector] = $this->buildGraph(ShopModule::class);
    $I->assertSame('local', $injector->resolve(ConfigFactoryService::class)->name);
    $I->assertSame('store', $modules->getConfig('data_source'));
  }

  /** @return array{ModuleManager, Injector} */
  private function buildGraph(string $root): array
  {
    $injector = Injector::createFresh();
    $modules = ModuleManager::createFresh($injector);
    $injector->add(ModuleManager::class, $modules);
    $injector->registerParameterResolver(new ConfigParameterResolver());
    $modules->setRootModuleClass($root);
    $modules->buildModuleTokensList($root);

    return [$modules, $injector];
  }
}

final readonly class ModuleSource
{
  public function __construct(public ?string $name, public ?string $inherited = null) {}
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class InjectModuleSource
{
  private ModuleSource $source;

  public function __construct()
  {
    $modules = ModuleManager::getInstance();
    $this->source = new ModuleSource($modules->getConfig('data_source'), $modules->getConfig('inherited'));
  }

  public function resolveParameterValue(): ModuleSource
  {
    return $this->source;
  }
}

final class ConfigParameterResolver implements ParameterResolverInterface
{
  public function supports(ReflectionParameter $parameter, Injector $injector): bool
  {
    return $parameter->getType()?->getName() === ModuleSource::class;
  }

  public function resolve(ReflectionParameter $parameter, Injector $injector): ModuleSource
  {
    return new ModuleSource(ModuleManager::getInstance()->getConfig('data_source'));
  }
}

#[Injectable]
final class StoreService
{
  public function __construct(public AdminService $admin, #[InjectModuleSource] public ModuleSource $source) {}
}

#[Injectable]
class AdminService
{
  public function __construct(#[InjectModuleSource] public ModuleSource $source) {}
}

#[Injectable]
final class CatalogService extends AdminService {}

#[Injectable]
final class ConfigFactoryService
{
  private function __construct(public ?string $name) {}

  public static function newInstance(): self
  {
    return new self(ModuleManager::getInstance()->getConfig('data_source'));
  }
}

#[Controller('settings')]
final class SettingsController
{
  public function __construct(#[InjectModuleSource] public ModuleSource $source) {}

  #[Get]
  public function getSourceName(): ?string
  {
    return $this->source->name;
  }
}

#[Injectable(options: ['scope' => Scope::REQUEST, 'durable' => false])]
final class AuditService
{
  public function __construct(public ModuleSource $source) {}
}

#[Injectable(options: ['scope' => Scope::TRANSIENT, 'durable' => false])]
final class FailingAdminService
{
  public function __construct(#[InjectModuleSource] ModuleSource $source)
  {
    throw new RuntimeException('Constructor failed');
  }
}

#[Module(providers: [AuditService::class])]
final class AuditModule {}

#[Module(
  providers: [AdminService::class, FailingAdminService::class, ConfigFactoryService::class],
  controllers: [SettingsController::class],
  imports: [AuditModule::class],
  exports: [AdminService::class],
  config: ['data_source' => 'local', 'private' => true],
)]
final class AdminConfigModule {}

#[Module(providers: [CatalogService::class])]
final class CatalogConfigModule {}

#[Module(
  imports: [AdminConfigModule::class, CatalogConfigModule::class],
  providers: [StoreService::class],
  config: ['data_source' => 'store', 'inherited' => 'store'],
)]
final class ShopModule {}

#[Module(
  imports: [CatalogConfigModule::class, AdminConfigModule::class],
  providers: [StoreService::class],
  config: ['data_source' => 'store', 'inherited' => 'store'],
)]
final class ReversedShopModule {}

#[Module(imports: [AdminConfigModule::class, CatalogConfigModule::class])]
final class NoDefaultShopModule {}

#[Module(imports: [AdminConfigModule::class, AuditModule::class], config: ['data_source' => 'store'])]
final class SharedShopModule {}

#[Module(imports: [AuditModule::class, AdminConfigModule::class], config: ['data_source' => 'store'])]
final class ReversedSharedShopModule {}

#[Module(imports: [AdminConfigModule::class, AuditModule::class], config: ['data_source' => 'local'])]
final class AgreeingShopModule {}

#[Module(imports: [AuditModule::class], config: ['data_source' => 'other'])]
final class OtherShopModule {}

#[Module(imports: [CyclicChildModule::class], config: ['data_source' => 'store', 'enabled' => true, 'inherited' => 'root'])]
final class CyclicShopModule {}

#[Module(imports: [CyclicShopModule::class], config: ['enabled' => false, 'inherited' => null])]
final class CyclicChildModule {}

#[Module(imports: [AdminConfigModule::class], providers: [AdminService::class], config: ['data_source' => 'store'])]
final class DuplicateServiceShopModule {}

#[Injectable]
final class ExportedConfigService
{
  public function __construct(public ModuleSource $source) {}
}

#[Module(providers: [ExportedConfigService::class], exports: [ExportedConfigService::class], config: ['data_source' => 'local'])]
final class ConfigExtensionModule implements ConfiguresInjectorInterface
{
  public function __construct(#[InjectModuleSource] private ModuleSource $source) {}

  public function configureInjector(Injector $injector): void
  {
    $injector->add('config-extension-source', $this->source);
    $injector->registerParameterResolver(new ConfigParameterResolver());
  }
}

#[Module(imports: [ConfigExtensionModule::class], config: ['data_source' => 'store'])]
final class ExtensionShopModule {}
