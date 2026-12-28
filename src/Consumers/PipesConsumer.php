<?php

namespace Assegai\Core\Consumers;

use Assegai\Core\Exceptions\Container\ContainerException;
use Assegai\Core\Exceptions\Container\EntryNotFoundException;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\BoundValuePipeInterface;
use Assegai\Core\Interfaces\IPipeTransform;
use Closure;
use ReflectionClass;

/** @internal */
final readonly class PipesConsumer
{
  public function __construct(private Injector $injector)
  {
  }

  /**
   * Transform input before binding, then run the pipes that need the typed value.
   * Each stage preserves declaration order.
   *
   * @param array<int, IPipeTransform|string>|IPipeTransform|string|null $pipes
   * @param (Closure(mixed): mixed)|null $bind
   */
  public function transform(mixed $value, array|IPipeTransform|string|null $pipes, ?Closure $bind = null): mixed
  {
    $boundPipes = [];
    foreach (is_array($pipes) ? $pipes : ($pipes === null ? [] : [$pipes]) as $pipe) {
      $instance = is_string($pipe) ? $this->resolvePipe($pipe) : $pipe;
      if ($instance instanceof BoundValuePipeInterface) {
        $boundPipes[] = $instance;
      } else {
        $value = $instance->transform($value);
      }
    }

    if ($bind !== null) {
      $value = $bind($value);
    }
    foreach ($boundPipes as $pipe) {
      $value = $pipe->transform($value);
    }

    return $value;
  }

  private function resolvePipe(string $class): IPipeTransform
  {
    if (!is_a($class, IPipeTransform::class, true)) {
      throw new EntryNotFoundException($class);
    }

    $reflection = new ReflectionClass($class);
    $pipe = $this->injector->has($class) || $this->injector->isInjectable($reflection)
      ? $this->injector->resolve($class)
      : $this->injector->instantiate($reflection);

    if (!$pipe instanceof IPipeTransform) {
      throw new ContainerException("The registered pipe $class must implement IPipeTransform.");
    }

    return $pipe;
  }
}
