<?php

namespace Assegai\Core;

use Assegai\Core\Attributes\Component;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\Consumers\MiddlewareConsumer;
use Assegai\Core\Enumerations\Scope;
use Assegai\Core\Exceptions\ConfigurationException;
use Assegai\Core\Exceptions\Container\ContainerException;
use Assegai\Core\Exceptions\Container\EntryNotFoundException;
use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Interfaces\AssegaiModuleInterface;
use Assegai\Core\Interfaces\ConfiguresInjectorInterface;
use Assegai\Core\Interfaces\SingletonInterface;
use Assegai\Core\Runtimes\ModuleResolutionContext;
use Assegai\Core\Util\Debug\Log;
use Assegai\Util\Path;
use Psr\Log\LoggerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * The ModuleManager class is responsible for managing the modules.
 *
 * @package Assegai\Core
 */
class ModuleManager implements SingletonInterface
{
  /**
   * @var ModuleManager|null The singleton instance of the ModuleManager.
   */
  protected static ?ModuleManager $instance = null;
  /** @var ReflectionAttribute[] $lastLoadedAttributes */
  protected array $lastLoadedAttributes = [];
  /**
   * @var ReflectionAttribute[] A list of all the imported module tokens
   */
  protected array $moduleTokens = [];
  /**
   * @var array<class-string, class-string[]> A map of module imports keyed by parent module class.
   */
  protected array $moduleImportsMap = [];
  /**
   * @var array<class-string, class-string[]> A map of module exports keyed by module class.
   */
  protected array $moduleExportsMap = [];
  /**
   * @var array<class-string, class-string|null> A map of module parents keyed by child module class.
   */
  protected array $moduleParentMap = [];
  /**
   * @var array<string, string[]> A map of all direct parent modules keyed by child module class.
   */
  protected array $moduleParentsMap = [];
  /**
   * @var array<string, bool> Cached module provider access decisions keyed by consumer and provider class.
   */
  protected array $moduleProviderAccessCache = [];
  /**
   * @var array<class-string> A list of all the controller tokens
   */
  protected array $controllerTokensList = [];
  /**
   * @var array<class-string> A list of all the imported module tokens
   */
  protected array $providerTokens = [];
  /**
   * @var array<string, non-empty-list<class-string>> Declaring modules keyed by provider class.
   */
  protected array $providerModuleMap = [];
  /**
   * @var array<class-string> A list of all the declared component class names.
   */
  protected array $declarationTokens = [];
  /**
   * @var array<string, Component> A map of all the declared component attributes.
   */
  protected array $declaredAttributes = [];
  /**
   * @var array<string, ReflectionClass> A map of all the declared component reflections.
   */
  protected array $declaredReflections = [];
  /**
   * @var array<string, object> A map of all the declared components.
   */
  protected array $declaredClassInstances = [];
  /**
   * @var array<string, string> A map of all the declared styles.
   */
  protected array $declaredStyles = [];
  /**
   * @var array<string, array<string, mixed>> Settings declared by each module.
   */
  private array $moduleConfig = [];
  /**
   * @var Injector The injector.
   */
  protected Injector $injector;
  /**
   * @var class-string The root module class.
   */
  protected string $rootModuleClass = '';
  /**
   * @var LoggerInterface The logger.
   */
  protected LoggerInterface $logger;
  /**
   * @var int The build iteration.
   */
  static int $buildIteration = 0;
  protected array $reflectionCache = ['rootToken' => []];
  protected array $attributesCache = [];
  /**
   * @var array A list of all the loaded styles.
   */
  protected array $loadedStyles = [];
  /**
   * @var array<class-string> A list of all the built declarations.
   */
  protected array $builtDeclarations = [];


  /**
   * Constructs a ModuleManager
   */
  private final function __construct(?Injector $injector = null)
  {
    $this->injector = $injector ?? Injector::getInstance();
    $this->logger = new ConsoleLogger(new ConsoleOutput());
  }

  /**
   * Returns the singleton instance of the ModuleManager.
   *
   * @return ModuleManager The singleton instance of the ModuleManager.
   */
  public static function getInstance(): ModuleManager
  {
    if ($context = ModuleResolutionContext::resolveCurrent()) {
      return $context->modules;
    }

    if (empty(self::$instance))
    {
      self::$instance = new ModuleManager();
    }

    return self::$instance;
  }

  /**
   * Creates a fresh module manager and promotes it to the active singleton for compatibility.
   *
   * @param Injector|null $injector
   * @return ModuleManager
   */
  public static function createFresh(?Injector $injector = null): ModuleManager
  {
    self::$instance = new ModuleManager($injector);
    return self::$instance;
  }

  /**
   * Sets the root module class. This is the entry point of the application.
   *
   * @param string $rootModuleClass The root module class.
   * @return void
   */
  public function setRootModuleClass(string $rootModuleClass): void
  {
    $this->rootModuleClass = $rootModuleClass;
  }

  /**
   * Returns the root module class.
   *
   * @return string The root module class.
   */
  public function getRootModuleClass(): string
  {
    return $this->rootModuleClass;
  }

  /**
   * Builds a list of all the imported module tokens.
   *
   * @param string $rootToken The root token.
   * @return void
   * @throws HttpException If the module is invalid.
   */
  public function buildModuleTokensList(string $rootToken): void
  {
    try {
      $this->setRootModuleClass($rootToken);
      $this->moduleTokens = [];
      $this->moduleImportsMap = [];
      $this->moduleExportsMap = [];
      $this->providerModuleMap = [];
      $this->moduleParentMap = [$rootToken => null];
      $this->moduleParentsMap = [$rootToken => []];
      $this->moduleProviderAccessCache = [];
      $this->moduleConfig = [];
      $this->declarationTokens = [];
      $stack = [$rootToken]; // Stack to simulate recursion
      $processedTokens = []; // Prevents redundant processing

      while (!empty($stack)) {
        $currentToken = array_pop($stack); // Process one module at a time

        if (isset($processedTokens[$currentToken])) {
          continue; // Skip already processed modules
        }

        // Cache ReflectionClass instances to avoid redundant reflection calls
        if (!isset($this->reflectionCache['rootToken'][$currentToken])) {
          $this->reflectionCache['rootToken'][$currentToken] = new ReflectionClass($currentToken);
        }

        // Load attributes (with caching)
        if (isset($this->attributesCache[$currentToken])) {
          $this->lastLoadedAttributes = $this->attributesCache[$currentToken];
        } else {
          $this->lastLoadedAttributes = $this->loadModuleAttributes($this->reflectionCache['rootToken'][$currentToken]);
          $this->attributesCache[$currentToken] = $this->lastLoadedAttributes;
        }

        if (!$this->isValidModule($this->lastLoadedAttributes)) {
          Log::error(__CLASS__, "Invalid Token ID: $currentToken");
          throw new HttpException();
        }

        $reflectionModuleAttribute = $this->lastLoadedAttributes[0];

        /** @var Module $module */
        $module = $reflectionModuleAttribute->newInstance();
        $imports = $module->imports;
        $exports = $module->exports;

        // Add module to processed list
        $processedTokens[$currentToken] = true;

        // Store module metadata
        $this->moduleTokens[$currentToken] = $reflectionModuleAttribute;
        $this->moduleImportsMap[$currentToken] = $imports;
        $this->moduleExportsMap[$currentToken] = $exports;
        $this->moduleConfig[$currentToken] = $module->config;
        foreach ($module->providers as $providerClass) {
          $this->providerModuleMap[$providerClass][] = $this->reflectionCache['rootToken'][$currentToken]->getName();
        }

        foreach ($module->declarations as $declaration) {
          $this->declarationTokens[] = $declaration;
        }

        // Push imports onto the stack for later processing
        foreach ($imports as $import) {
          $this->moduleParentsMap[$import] ??= [];

          if (!in_array($currentToken, $this->moduleParentsMap[$import], true)) {
            $this->moduleParentsMap[$import][] = $currentToken;
          }

          if (!array_key_exists($import, $this->moduleParentMap)) {
            $this->moduleParentMap[$import] = $currentToken;
          }

          if (!isset($processedTokens[$import])) {
            $stack[] = $import;
          }
        }

        // Discover the entire graph before constructing any exported providers.
        foreach ($exports as $export) {
          if (!isset($processedTokens[$export]) && $this->isModuleClass($export)) {
            $stack[] = $export;
          }
        }
      }
    } catch (ReflectionException $e) {
      throw new HttpException($e->getMessage(), previous: $e);
    }
  }

  /**
   * Builds a map of all the declared components.
   *
   * @return void
   * @throws HttpException If something went wrong while building the declaration map.
   */
  public function buildDeclarationMap(): void
  {
    try {
      foreach ($this->declarationTokens as $declarationToken) {
        if (in_array($declarationToken, $this->builtDeclarations)) {
          continue;
        }
        $componentClassReflection = new ReflectionClass($declarationToken);
        $componentAttributeInstance = $this->getComponentAttribute($componentClassReflection);

        if (!$componentAttributeInstance) {
          continue;
        }

        $this->declaredAttributes[$componentAttributeInstance->selector] = $componentAttributeInstance;
        $this->declaredReflections[$componentAttributeInstance->selector] = $componentClassReflection;
        $this->declaredClassInstances[$componentAttributeInstance->selector] = $componentClassReflection->newInstance();
        $this->declaredStyles[$componentAttributeInstance->selector] = '';

        if ($componentAttributeInstance->styleUrls) {
          foreach ($componentAttributeInstance->styleUrls as $styleUrl) {
            $stylesheetFilename = Path::normalize(Path::join(dirname($componentClassReflection->getFileName()), $styleUrl));
            if (in_array($stylesheetFilename, $this->loadedStyles)) {
              continue;
            }
            $this->declaredStyles[$componentAttributeInstance->selector] .=
              file_get_contents($stylesheetFilename) ?: throw new HttpException("Failed to read stylesheet file $stylesheetFilename.");
            $this->loadedStyles[] = $stylesheetFilename;
          }
        } else {
          foreach ($componentAttributeInstance->styles as $style) {
            $this->declaredStyles[$componentAttributeInstance->selector] .= $style;
          }
        }

        $this->builtDeclarations[] = $declarationToken;
      }
    } catch (ReflectionException $exception) {
      throw new HttpException($exception->getMessage(), previous: $exception);
    }
  }

  /**
   * Returns a list of all the imported module tokens.
   *
   * @return ReflectionAttribute[] A list of all the imported module tokens.
   */
  public function getModuleTokens(): array
  {
    return $this->moduleTokens;
  }

  /**
   * Returns the imported child modules for the given module class.
   *
   * @param string $moduleClass
   * @return class-string[]
   */
  public function getImportedModules(string $moduleClass): array
  {
    return $this->moduleImportsMap[$moduleClass] ?? [];
  }

  /**
   * Returns the parent module for the given module class.
   *
   * @param string $moduleClass
   * @return class-string|null
   */
  public function getParentModule(string $moduleClass): ?string
  {
    return $this->moduleParentMap[$moduleClass] ?? null;
  }

  /**
   * Returns all direct parent modules for the given module class.
   *
   * @param string $moduleClass
   * @return string[]
   */
  public function getParentModules(string $moduleClass): array
  {
    return $this->moduleParentsMap[$moduleClass] ?? [];
  }

  /**
   * Returns a list of all the imported module tokens.
   *
   * @return array A list of all the imported module tokens.
   */
  public function getProviderTokens(): array
  {
    return $this->providerTokens;
  }

  /**
   * Allows modules to register route-bound middleware once controller metadata has been resolved.
   *
   * @param MiddlewareConsumer $consumer
   * @return void
   * @throws ContainerException
   * @throws ReflectionException
   */
  public function configureMiddleware(MiddlewareConsumer $consumer): void
  {
    foreach (array_keys($this->moduleTokens) as $moduleClass) {
      if (!is_subclass_of($moduleClass, AssegaiModuleInterface::class)) {
        continue;
      }

      $moduleInstance = $this->instantiateModule($moduleClass);
      $moduleInstance->configure($consumer);
    }
  }

  /**
   * Allows imported modules to contribute injector extensions before provider resolution begins.
   *
   * This is how optional packages can teach the framework about package-specific parameter
   * resolution without core hardcoding those packages directly.
   *
   * @return void
   * @throws ContainerException
   * @throws ReflectionException
   */
  public function configureInjectorExtensions(): void
  {
    foreach (array_keys($this->moduleTokens) as $moduleClass) {
      if (!is_subclass_of($moduleClass, ConfiguresInjectorInterface::class)) {
        continue;
      }

      /** @var ConfiguresInjectorInterface $moduleInstance */
      $moduleInstance = $this->instantiateClass($moduleClass);
      $moduleInstance->configureInjector($this->injector);
    }
  }

  /**
   * Determines if the given module is valid.
   *
   * @param array $lastLoadedAttributes The last loaded attributes.
   * @return bool True if the given module is valid, false otherwise.
   */
  private function isValidModule(array $lastLoadedAttributes): bool
  {
    return !empty($lastLoadedAttributes);
  }

  /**
   * Builds a list of all the provider tokens.
   *
   * @return void
   * @throws EntryNotFoundException If the provider is not found.
   * @throws ContainerException
   * @throws ReflectionException
   */
  public function buildProviderTokensList(): void
  {
    $this->providerTokens = [];
    $this->moduleProviderAccessCache = [];

    foreach (array_keys($this->providerModuleMap) as $tokenId) {
      if ($provider = $this->validateProvider($tokenId)) {
        $this->providerTokens[$tokenId] = $provider;
        if ($this->injector->getDependencyScope($tokenId, $provider) === Scope::DEFAULT) {
          $this->injector->resolve($tokenId);
        }
      }
    }

    foreach ($this->moduleExportsMap as $exports) {
      foreach ($exports as $export) {
        if (!isset($this->moduleTokens[$export]) && !isset($this->providerTokens[$export])
          && $this->shouldCacheExportedDependency($export)) {
          $this->injector->resolve($export);
        }
      }
    }
  }

  /**
   * Validates the given provider.
   *
   * @param string $tokenId The token ID of the provider.
   * @return ReflectionAttribute|null The reflection class of the provider.
   * @throws EntryNotFoundException If the provider is not found.
   */
  private function validateProvider(string $tokenId): ?ReflectionClass
  {
    try {
      if (!isset($this->reflectionCache[$tokenId])) {
        $this->reflectionCache[$tokenId] = new ReflectionClass($tokenId);
      }
      $reflectionClass = $this->reflectionCache[$tokenId];
      $className = $reflectionClass->getName();

      if (!isset($this->attributesCache['injectable'][$className])) {
        $this->attributesCache['injectable'][$className] = $reflectionClass->getAttributes(Injectable::class);
      }

      $this->lastLoadedAttributes = $this->attributesCache['injectable'][$className];
      return !empty($this->lastLoadedAttributes) ? $reflectionClass : null;
    } catch (ReflectionException) {
      throw new EntryNotFoundException($tokenId);
    }
  }

  /**
   * Determines whether the given class is decorated with #[Injectable].
   *
   * @param ReflectionClass $reflectionClass
   * @return bool
   */
  private function isInjectable(ReflectionClass $reflectionClass): bool
  {
    $className = $reflectionClass->getName();

    if (!isset($this->attributesCache['injectable'][$className])) {
      $this->attributesCache['injectable'][$className] = $reflectionClass->getAttributes(Injectable::class);
    }

    return !empty($this->attributesCache['injectable'][$className]);
  }

  /**
   * Loads the module attributes.
   *
   * @param ReflectionClass $reflectionClass The reflection class.
   * @return array The module attributes.
   */
  private function loadModuleAttributes(ReflectionClass $reflectionClass): array
  {
    return $reflectionClass->getAttributes(Module::class);
  }

  /**
   * Determines whether the exported token is a module class that should be traversed.
   *
   * @param string $tokenId
   * @return bool
   */
  private function isModuleClass(string $tokenId): bool
  {
    try {
      if (!isset($this->reflectionCache['rootToken'][$tokenId])) {
        $this->reflectionCache['rootToken'][$tokenId] = new ReflectionClass($tokenId);
      }

      return !empty($this->loadModuleAttributes($this->reflectionCache['rootToken'][$tokenId]));
    } catch (ReflectionException) {
      return false;
    }
  }

  /**
   * Determines whether an exported dependency should be cached at the application level.
   *
   * Request-scoped and transient providers stay lazy so reusable workers do not pin
   * request-bound dependencies into the long-lived application graph.
   *
   * @param string $tokenId
   * @return bool
   * @throws ReflectionException
   */
  private function shouldCacheExportedDependency(string $tokenId): bool
  {
    if (!class_exists($tokenId) && !interface_exists($tokenId)) {
      return true;
    }

    if (!isset($this->reflectionCache[$tokenId])) {
      $this->reflectionCache[$tokenId] = new ReflectionClass($tokenId);
    }

    $reflectionClass = $this->reflectionCache[$tokenId];

    if (!$this->isInjectable($reflectionClass)) {
      return true;
    }

    return $this->injector->getDependencyScope($tokenId, $reflectionClass) === Scope::DEFAULT;
  }

  /**
   * Creates an instance of the given class using DI-resolved constructor dependencies where available.
   *
   * @param class-string $className
   * @return object
   * @throws ContainerException
   * @throws ReflectionException
   */
  private function instantiateClass(string $className): object
  {
    if (!isset($this->reflectionCache['rootToken'][$className])) {
      $this->reflectionCache['rootToken'][$className] = new ReflectionClass($className);
    }

    return $this->injector->instantiate($this->reflectionCache['rootToken'][$className], $className);
  }

  /**
   * Creates an instance of the given module class using DI-resolved constructor dependencies where available.
   *
   * @param class-string<AssegaiModuleInterface> $moduleClass
   * @return AssegaiModuleInterface
   * @throws ContainerException
   * @throws ReflectionException
   */
  private function instantiateModule(string $moduleClass): AssegaiModuleInterface
  {
    /** @var AssegaiModuleInterface */
    return $this->instantiateClass($moduleClass);
  }

  /**
   * Returns the owning module class for the given provider when it belongs to the app graph.
   *
   * @param string $providerClass
   * @return class-string|null
   */
  public function getProviderOwnerModule(string $providerClass): ?string
  {
    $owners = $this->providerModuleMap[$providerClass] ?? [];
    return $owners[array_key_last($owners)] ?? null;
  }

  /**
   * Determines whether the consumer module can access the given provider.
   *
   * Providers are visible within their declaring module, across imported module exports,
   * and from a child module to exports declared by its ancestor modules.
   *
   * @param class-string $consumerModuleClass
   * @param class-string $providerClass
   * @return bool
   */
  public function canModuleAccessProvider(string $consumerModuleClass, string $providerClass): bool
  {
    $cacheKey = $consumerModuleClass . '::' . $providerClass;

    if (array_key_exists($cacheKey, $this->moduleProviderAccessCache)) {
      return $this->moduleProviderAccessCache[$cacheKey];
    }

    return $this->moduleProviderAccessCache[$cacheKey] = $this->resolveModuleProviderAccess(
      consumerModuleClass: $consumerModuleClass,
      providerClass: $providerClass,
    );
  }

  /**
   * Describes why a module provider access check failed.
   *
   * @param string $consumerModuleClass
   * @param string $providerClass
   * @return string
   */
  public function describeProviderAccessFailure(string $consumerModuleClass, string $providerClass): string
  {
    $ownerModule = $this->getProviderOwnerModule($providerClass);

    if (null === $ownerModule) {
      return sprintf(
        "%s is not registered as a provider in the active module graph.",
        $providerClass,
      );
    }

    if (!$this->moduleExportsProvider($ownerModule, $providerClass)) {
      return sprintf(
        "%s declares %s but does not export it.",
        $ownerModule,
        $providerClass,
      );
    }

    $hiddenParentBranches = [];

    foreach ($this->getParentModules($consumerModuleClass) as $parentModule) {
      if (!$this->moduleOrAncestorBranchesExportProvider($parentModule, $providerClass)) {
        $hiddenParentBranches[] = $parentModule;
      }
    }

    if ([] !== $hiddenParentBranches) {
      return sprintf(
        "%s exports %s, but it is not visible to %s through every parent branch. Re-export it from %s or one of its ancestors.",
        $ownerModule,
        $providerClass,
        $consumerModuleClass,
        implode(', ', $hiddenParentBranches),
      );
    }

    return sprintf(
      "%s exports %s, but %s does not import a module that exports it and no ancestor module re-exports it.",
      $ownerModule,
      $providerClass,
      $consumerModuleClass,
    );
  }

  /**
   * Resolves whether the consumer module can access the given provider.
   *
   * @param string $consumerModuleClass
   * @param string $providerClass
   * @return bool
   */
  private function resolveModuleProviderAccess(string $consumerModuleClass, string $providerClass): bool
  {
    $ownerModule = $this->getProviderOwnerModule($providerClass);

    if (null === $ownerModule) {
      return true;
    }

    if ($ownerModule === $consumerModuleClass) {
      return true;
    }

    foreach ($this->getImportedModules($consumerModuleClass) as $importedModule) {
      if ($this->moduleExportsProvider($importedModule, $providerClass)) {
        return true;
      }
    }

    return $this->ancestorBranchesExportProvider($consumerModuleClass, $providerClass);
  }

  /**
   * Determines whether all possible parent branches expose the provider to this module.
   *
   * A module class may be imported by multiple parents. Since providers are keyed by class,
   * parent-derived visibility must be true for every parent branch to avoid import-order leaks.
   *
   * @param string $moduleClass
   * @param string $providerClass
   * @return bool
   */
  private function ancestorBranchesExportProvider(string $moduleClass, string $providerClass): bool
  {
    $parents = $this->getParentModules($moduleClass);

    if ([] === $parents) {
      return false;
    }

    foreach ($parents as $parentModule) {
      if (!$this->moduleOrAncestorBranchesExportProvider($parentModule, $providerClass)) {
        return false;
      }
    }

    return true;
  }

  /**
   * Determines whether the module or every possible parent branch exports the provider.
   *
   * @param string $moduleClass
   * @param string $providerClass
   * @param array<int, string> $visitedModules
   * @return bool
   */
  private function moduleOrAncestorBranchesExportProvider(
    string $moduleClass,
    string $providerClass,
    array $visitedModules = [],
  ): bool
  {
    if ($this->moduleExportsProvider($moduleClass, $providerClass)) {
      return true;
    }

    if (in_array($moduleClass, $visitedModules, true)) {
      return false;
    }

    $visitedModules[] = $moduleClass;
    $parents = $this->getParentModules($moduleClass);

    if ([] === $parents) {
      return false;
    }

    foreach ($parents as $parentModule) {
      if (!$this->moduleOrAncestorBranchesExportProvider($parentModule, $providerClass, $visitedModules)) {
        return false;
      }
    }

    return true;
  }

  /**
   * Determines whether the given module exports the provider directly or through a re-exported module.
   *
   * @param string $moduleClass
   * @param string $providerClass
   * @param array<int, string> $visitedModules
   * @return bool
   */
  private function moduleExportsProvider(string $moduleClass, string $providerClass, array $visitedModules = []): bool
  {
    if (in_array($moduleClass, $visitedModules, true)) {
      return false;
    }

    $visitedModules[] = $moduleClass;

    foreach ($this->moduleExportsMap[$moduleClass] ?? [] as $export) {
      if ($export === $providerClass) {
        return true;
      }

      if ($this->isModuleClass($export) && $this->moduleExportsProvider($export, $providerClass, $visitedModules)) {
        return true;
      }
    }

    return false;
  }

  /**
   * Reads the consumer's module settings during injection, or the root settings
   * outside injection. An explicit module selects its own branch of the graph.
   * @throws ConfigurationException When the consumer has conflicting defaults.
   */
  public function getConfig(string $key, ?string $moduleClass = null): mixed
  {
    $context = ModuleResolutionContext::resolveCurrent();
    if ($moduleClass !== null) {
      if (!isset($this->moduleTokens[$moduleClass])) {
        throw new ConfigurationException("Unknown module $moduleClass.");
      }
      $pending = [$moduleClass];
    } elseif ($context?->modules === $this && $context->module !== null) {
      $pending = [$context->module];
    } elseif ($context?->modules === $this) {
      $pending = $this->providerModuleMap[$context->consumer] ?? [$this->rootModuleClass];
    } else {
      $pending = [$this->rootModuleClass];
    }

    // Stop at the nearest declaration on each import path. A shared provider
    // has one instance, so all paths must select the same value for this key.
    $visited = [];
    $source = null;
    $value = null;
    while ($pending !== []) {
      $module = array_pop($pending);
      if (isset($visited[$module])) {
        continue;
      }
      $visited[$module] = true;
      $settings = $this->moduleConfig[$module] ?? [];
      if ($module !== $this->rootModuleClass && !array_key_exists($key, $settings)) {
        foreach ($this->getParentModules($module) ?: [$this->rootModuleClass] as $parent) {
          $pending[] = $parent;
        }
        continue;
      }

      $candidate = $settings[$key] ?? null;
      if ($source !== null && $value !== $candidate) {
        throw new ConfigurationException("Conflicting '$key' settings in $source and $module. Set '$key' on the shared module.");
      }
      $source = $module;
      $value = $candidate;
    }

    return $value;
  }

  /**
   * Returns a list of all the declared components.
   *
   * @return Component[] A list of all the declared components.
   */
  public function getDeclaredAttributes(): array
  {
    return $this->declaredAttributes;
  }

  /**
   * Returns a list of all the declared components.
   *
   * @return ReflectionClass[] A list of all the declared components.
   */
  public function getDeclaredReflections(): array
  {
    return $this->declaredReflections;
  }

  /**
   * Returns a list of all the declared components.
   *
   * @return object[] A list of all the declared components.
   */
  public function getDeclarations(): array
  {
    return $this->declaredClassInstances;
  }

  /**
   * Returns a list of all the declared styles.
   *
   * @return string[] A list of all the declared styles.
   */
  public function getDeclaredStyles(): array
  {
    return $this->declaredStyles;
  }

  /**
   * Returns the component attribute for the given reflection.
   *
   * @param ReflectionClass $reflection The reflection class.
   * @return false|Component The component attribute if found, false otherwise.
   */
  private function getComponentAttribute(ReflectionClass $reflection): false|Component
  {
    $componentAttributes = $reflection->getAttributes(Component::class);

    if (!$componentAttributes) {
      return false;
    }

    return $componentAttributes[0]->newInstance();
  }

}
