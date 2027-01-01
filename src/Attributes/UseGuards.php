<?php

namespace Assegai\Core\Attributes;

use Assegai\Core\Exceptions\GuardException;
use Assegai\Core\Exceptions\Http\ForbiddenException;
use Assegai\Core\Interfaces\ICanActivate;
use Attribute;
use ReflectionClass;
use Throwable;

/**
 * Requires all listed guards on a module, controller or handler. Module and
 * mounting-controller declarations also protect imported routes by default.
 */
#[Attribute]
class UseGuards
{
  /** @var array<int, ICanActivate|string> */
  public readonly array $guards;
  /** @var class-string<Throwable> */
  public readonly string $exceptionClassName;

  /**
   * @param array<int, ICanActivate|string|array<int, ICanActivate|string>>|ICanActivate|string $guard
   * @throws GuardException
   */
  public function __construct(
    protected readonly array|ICanActivate|string $guard,
    string $exceptionClassName = ForbiddenException::class,
    public readonly bool $cascade = true,
  )
  {
    if (!is_a($exceptionClassName, Throwable::class, true)) {
      throw new GuardException('The guard denial class must implement Throwable.');
    }
    $exception = new ReflectionClass($exceptionClassName);
    if (!$exception->isInstantiable() || $exception->getConstructor()?->getNumberOfRequiredParameters() > 0) {
      throw new GuardException('The guard denial class must be constructible without arguments.');
    }
    $this->exceptionClassName = $exceptionClassName;
    $this->guards = $this->normalizeGuards($this->guard);
  }

  /**
   * Returns a normalized flat list of guard definitions.
   *
   * @param array<int, ICanActivate|string|array<int, ICanActivate|string>>|ICanActivate|string $guardsList The list of guards.
   * @return array<int, ICanActivate|string> Returns an array of guard definitions.
   * @throws GuardException
   */
  private function normalizeGuards(array|ICanActivate|string $guardsList): array
  {
    $guards = [];

    if (!is_array($guardsList)) {
      return [$guardsList];
    }

    foreach ($guardsList as $guard) {
      if (is_array($guard)) {
        $guards = [...$guards, ...$this->normalizeGuards($guard)];
      } elseif ($guard instanceof ICanActivate || is_string($guard)) {
        $guards[] = $guard;
      } else {
        throw new GuardException(message: 'Invalid guard type');
      }
    }

    return $guards;
  }
}
