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
  /** @param list<IPipeTransform|string> $globalPipes */
  public function __construct(private Injector $injector, private array $globalPipes = [])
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
    $localPipes = is_array($pipes) ? array_values($pipes) : ($pipes === null ? [] : [$pipes]);
    foreach ([...$this->globalPipes, ...$localPipes] as $pipe) {
      $instance = $this->resolvePipe($pipe);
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

  private function resolvePipe(mixed $class): IPipeTransform
  {
    if ($class instanceof IPipeTransform) {
      return $class;
    }
    if (!is_string($class)) {
      throw new ContainerException('Each pipe must implement IPipeTransform.');
    }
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
