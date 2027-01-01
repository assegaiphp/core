<?php

namespace Assegai\Core\Routing;

use Assegai\Core\Attributes\UseGuards;
use ReflectionAttribute;
use ReflectionClass;

/**
 * Immutable guard declarations for one route mount. Keep attribute metadata,
 * never the result of an access decision or an injected request dependency.
 *
 * @internal
 */
final readonly class GuardScope
{
  /** @param list<ReflectionAttribute<UseGuards>> $declarations */
  public function __construct(
    public array $declarations = [],
    public string $key = '',
  ) {}

  /**
   * Return the policy for local controllers and the one passed to imports.
   *
   * @param ReflectionClass<object> $owner
   * @return array{self, self}
   */
  public function withDeclaration(ReflectionClass $owner): array
  {
    $attribute = $owner->getAttributes(UseGuards::class)[0] ?? null;
    if ($attribute === null) {
      return [$this, $this];
    }

    $declaration = $attribute->newInstance();
    $definitions = [];
    foreach ($declaration->guards as $guard) {
      // Two configured instances can have different options, even for the
      // same class. Identify them by declaration without serializing state.
      $definitions[] = is_string($guard) ? $guard : [$owner->getName(), $guard::class];
    }
    $key = hash('sha256', $this->key . serialize([$definitions, $declaration->exceptionClassName]));
    $local = new self([...$this->declarations, $attribute], $key);

    return [$local, $declaration->cascade ? $local : $this];
  }
}
