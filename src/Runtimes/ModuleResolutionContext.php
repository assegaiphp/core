<?php

namespace Assegai\Core\Runtimes;

use Assegai\Core\ModuleManager;
use Closure;

/**
 * The application and consumer being constructed by the injector.
 * Package attributes can read the correct module even inside their constructors.
 *
 * @internal
 */
final readonly class ModuleResolutionContext
{
  public function __construct(
    public ModuleManager $modules,
    public string $consumer,
    public ?string $module = null,
  ) {}

  public static function resolveCurrent(): ?self
  {
    return RuntimeContext::get(self::class);
  }

  /**
   * @template T of object
   * @param Closure(): T $construct
   * @return T
   */
  public function run(Closure $construct): object
  {
    $previous = self::resolveCurrent();
    RuntimeContext::set(self::class, $this);
    try {
      return $construct();
    } finally {
      if ($previous === null) {
        RuntimeContext::forget(self::class);
      } else {
        RuntimeContext::set(self::class, $previous);
      }
    }
  }
}
