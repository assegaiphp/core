<?php

namespace Assegai\Core\Routing;

use Assegai\Core\Attributes\HostParam;
use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Query;
use Assegai\Core\Attributes\Param;
use Assegai\Core\Attributes\Req;
use Assegai\Core\Attributes\Res;
use Assegai\Core\Attributes\UploadedFile;
use Assegai\Core\Consumers\PipesConsumer;
use Assegai\Core\Exceptions\Container\ContainerException;
use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Requests\RequestQuery;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\IPipeTransform;
use Assegai\Core\Util\TypeManager;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use stdClass;

/** @internal Resolves each handler argument once against the request being dispatched. */
final readonly class RequestParameterBinder
{
  private const array SOURCES = [
    Body::class, Param::class, Query::class, HostParam::class, UploadedFile::class, Req::class, Res::class,
  ];

  private PipesConsumer $consumer;

  /** @param list<IPipeTransform|string> $globalPipes */
  public function __construct(private Injector $injector, array $globalPipes = [])
  {
    $this->consumer = new PipesConsumer($injector, $globalPipes);
  }

  public function bind(ReflectionParameter $parameter, Request $request): mixed
  {
    $attributes = $parameter->getAttributes();
    $source = null;
    $arguments = [];

    foreach ($attributes as $attribute) {
      $name = $attribute->getName();
      if (!in_array($name, self::SOURCES, true)) {
        continue;
      }

      if ($source !== null) {
        throw new ContainerException("Parameter {$parameter->getName()} can have only one request source.");
      }
      // Attribute constructors read the ambient request. Use the supplied snapshot instead.
      $source = $name;
      $arguments = $attribute->getArguments();
    }

    if ($source !== null) {
      return match ($source) {
        Req::class => $request,
        Res::class => Response::resolveCurrent(),
        Body::class => $this->bindInput($parameter, $request->getBody(), ...$arguments),
        Param::class => $this->bindInput($parameter, (object)$request->getParams(), ...$arguments),
        HostParam::class => $this->bindInput($parameter, (object)$request->getHostParams(), ...$arguments),
        Query::class => $this->bindInput($parameter, $request->getQuery(), ...$arguments),
        UploadedFile::class => $this->bindInput(
          $parameter, $request->getFile(), pipes: $arguments['pipeTransform'] ?? $arguments[0] ?? null,
        ),
      };
    }

    // Custom values and server metadata are already resolved by their attributes.
    foreach ($attributes as $attribute) {
      $instance = $attribute->newInstance();
      if (property_exists($instance, 'value')) {
        return $instance->value;
      }
    }

    $type = $parameter->getType();
    if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
      $class = $type->getName();
      if (!is_a($class, stdClass::class, true)) {
        return $this->injector->resolve($class, $attributes);
      }
      return $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;
    }

    return $this->bindImplicitRouteParameter($parameter, $request);
  }

  /**
   * @param array<int, IPipeTransform|string>|IPipeTransform|string|null $pipes
   */
  public function bindInput(
    ?ReflectionParameter $parameter,
    mixed $value,
    ?string $key = null,
    array|IPipeTransform|string|null $pipes = null,
  ): mixed {
    $hasKey = $key !== null && $key !== '';
    if ($hasKey) {
      $fields = $value instanceof RequestQuery ? $value->toArray() : (array)$value;
      if (!array_key_exists($key, $fields)) {
        if ($parameter?->isDefaultValueAvailable()) {
          return $parameter->getDefaultValue();
        }
        if ($parameter !== null && !$parameter->allowsNull()) {
          throw new BadRequestException("Missing request field '$key'.");
        }
        return null;
      }
      $value = $fields[$key];
    }

    return $this->consumer->transform(
      $value,
      $pipes,
      $parameter === null ? null : static fn(mixed $input) => TypeManager::bindRequestValue(
        $parameter->getType(), $parameter->getName(), $input, wholeInput: !$hasKey,
      ),
    );
  }

  private function bindImplicitRouteParameter(ReflectionParameter $parameter, Request $request): mixed
  {
    $values = $request->getParams();
    $value = $values[$parameter->getName()] ?? $values[$parameter->getPosition()] ?? null;
    if ($value === null) {
      return $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;
    }

    $type = $parameter->getType();
    if ($type instanceof ReflectionUnionType) {
      foreach ($type->getTypes() as $member) {
        if ($member instanceof ReflectionNamedType && $member->isBuiltin() && $member->getName() !== 'null') {
          $type = $member;
          break;
        }
      }
    }

    if ($type !== null && !$type instanceof ReflectionNamedType) {
      throw new ContainerException("Cannot infer a route binding for {$parameter->getName()}.");
    }

    return $this->consumer->transform($value, null, static fn(mixed $input) => match ($type?->getName()) {
      // Preserve the route shorthand for boolean labels and single-element arrays.
      'bool' => filter_var($input, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool)$input,
      'array' => is_array($input) ? $input : [$input],
      default => TypeManager::bindRequestValue($type, $parameter->getName(), $input),
    });
  }
}
