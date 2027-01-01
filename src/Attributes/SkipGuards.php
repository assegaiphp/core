<?php

namespace Assegai\Core\Attributes;

use Assegai\Core\Exceptions\ConfigurationException;
use Assegai\Core\Interfaces\ICanActivate;
use Attribute;

/**
 * Exempts this controller or handler from the named outer guards only.
 * Guards declared directly on the same target still run.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class SkipGuards
{
  /** @var list<string> */
  public array $guards;

  /** @param class-string<ICanActivate>|list<class-string<ICanActivate>> $guards */
  public function __construct(string|array $guards)
  {
    $names = [];
    foreach ((array) $guards as $guard) {
      if (!is_string($guard) || trim($guard, '\\') === '') {
        throw new ConfigurationException('SkipGuards requires a guard class name.');
      }
      $names[] = strtolower(ltrim($guard, '\\'));
    }

    if (!$names) {
      throw new ConfigurationException('SkipGuards requires at least one guard class name.');
    }
    $this->guards = $names;
  }
}
