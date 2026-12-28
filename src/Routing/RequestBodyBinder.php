<?php

namespace Assegai\Core\Routing;

use Assegai\Core\Consumers\PipesConsumer;
use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\IPipeTransform;
use Assegai\Core\Util\TypeManager;
use ReflectionParameter;

/** @internal */
final readonly class RequestBodyBinder
{
  public function __construct(private Injector $injector)
  {
  }

  /**
   * @param array<int, IPipeTransform|string>|IPipeTransform|string|null $pipes
   */
  public function bind(
    Request $request,
    ?ReflectionParameter $parameter,
    ?string $key = null,
    array|IPipeTransform|string|null $pipes = null,
  ): mixed {
    $value = $request->getBody();
    if ($key !== null && $key !== '') {
      if ($value === null || !property_exists($value, $key)) {
        if ($parameter?->isDefaultValueAvailable()) {
          return $parameter->getDefaultValue();
        }
        if ($parameter !== null && !$parameter->allowsNull()) {
          throw new BadRequestException("Missing request body field '$key'.");
        }
        return null;
      }
      $value = $value->{$key};
    }

    return (new PipesConsumer($this->injector))->transform(
      $value,
      $pipes,
      $parameter === null ? null : static fn(mixed $input) => TypeManager::bindBodyValue($parameter, $input),
    );
  }
}
