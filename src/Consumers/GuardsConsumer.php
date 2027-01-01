<?php

namespace Assegai\Core\Consumers;

use Assegai\Core\Attributes\UseGuards;
use Assegai\Core\Exceptions\Container\ContainerException;
use Assegai\Core\Exceptions\GuardException;
use Assegai\Core\ExecutionContext;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\ICanActivate;
use Assegai\Core\Interfaces\IOnGuard;
use Assegai\Core\Runtimes\RuntimeContext;
use ReflectionClass;
use ReflectionException;

/**
 * Consumes guards.
 */
final class GuardsConsumer
{
  /**
   * The singleton instance.
   *
   * @var ?self
   */
  private static ?self $instance = null;

  /**
   * Constructs a new GuardsConsumer instance.
   */
  public function __construct(private readonly ?Injector $injector = null)
  {
  }

  /**
   * Returns the singleton instance of the GuardsConsumer.
   *
   * @return static The singleton instance of the GuardsConsumer.
   */
  public static function getInstance(): self
  {
    return self::$instance ??= new self();
  }

  /** @param list<string> $exemptions */
  public function enforce(
    UseGuards $registration,
    ExecutionContext $context,
    array $exemptions = [],
    ?object $controller = null,
  ): void
  {
    $guards = $registration->guards;
    if ($exemptions) {
      $guards = array_filter($guards, static function (string|ICanActivate $guard) use ($exemptions): bool {
        $name = is_string($guard) ? $guard : $guard::class;
        return !in_array(strtolower(ltrim($name, '\\')), $exemptions, true);
      });
    }
    if ($this->canActivate($guards, $context)) {
      return;
    }
    if ($controller instanceof IOnGuard) {
      $controller->onGuard($context);
    }
    throw new $registration->exceptionClassName();
  }

  /**
   * Determines if all guards can activate.
   *
   * @param array<array-key, mixed> $guards The guards.
   * @param ExecutionContext $context The execution context.
   * @return bool True if all guards can activate, false otherwise.
   * @throws ContainerException
   * @throws GuardException
   * @throws ReflectionException
   */
  public function canActivate(array $guards, ExecutionContext $context): bool
  {
    foreach ($guards as $guard) {
      if (is_array($guard)) {
        if (!$this->canActivate($guard, $context)) {
          return false;
        }
        continue;
      }

      if (is_string($guard)) {
        $guard = $this->resolveGuard($guard);
      }
      if (!$guard instanceof ICanActivate) {
        throw new GuardException(message: 'Invalid guard type');
      }
      if (!$guard->canActivate($context)) {
        return false;
      }
    }

    return true;
  }

  /**
   * @return ICanActivate
   * @throws ContainerException
   * @throws GuardException
   * @throws ReflectionException
   */
  private function resolveGuard(string $guardClass): ICanActivate
  {
    $injector = $this->injector ?? Injector::getInstance();
    $reflection = class_exists($guardClass) ? new ReflectionClass($guardClass) : null;
    if ($reflection && $injector->isNotInjectable($reflection)
      && !$injector->has($guardClass) && RuntimeContext::get($guardClass) === null) {
      // Plain guard classes still use the application's normal constructor
      // resolution. An injectable's failed resolution must never be retried
      // with a different set of dependency visibility rules.
      if (!$reflection->isInstantiable() || !$reflection->implementsInterface(ICanActivate::class)) {
        throw new GuardException(message: "$guardClass must be an instantiable guard");
      }
      $instance = $injector->instantiate($reflection);
    } else {
      $instance = $injector->resolve($guardClass);
    }

    if (!$instance instanceof ICanActivate) {
      throw new GuardException(message: "$guardClass must implement ICanActivate");
    }

    return $instance;
  }
}
