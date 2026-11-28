<?php

declare(strict_types=1);

namespace Assegai\Core\Development;

use InvalidArgumentException;

/** Verified locations for state actions that do not bootstrap an application. */
final readonly class ReloadStatePaths
{
  public function __construct(
    public string $applicationRoot,
    public string $runtimeRoot,
    public string $stateDirectory,
  ) {
    foreach ([$applicationRoot, $runtimeRoot, $stateDirectory] as $directory) {
      if ($directory === '' || preg_match('/[\x00-\x1f\x7f]/', $directory) === 1 || str_contains($directory, '://')) {
        throw new InvalidArgumentException('Development state paths must be canonical absolute local directories.');
      }
      clearstatcache(true, $directory);
      if (!is_dir($directory) || realpath($directory) !== $directory) {
        throw new InvalidArgumentException('Development state paths must be existing canonical absolute directories.');
      }
    }
  }
}
