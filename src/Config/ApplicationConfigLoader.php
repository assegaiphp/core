<?php

namespace Assegai\Core\Config;

use Assegai\Core\ApplicationPaths;
use Assegai\Core\Exceptions\ConfigurationException;
use Assegai\Core\Util\Paths;

/**
 * Loads and merges the application's PHP configuration fragments.
 */
final class ApplicationConfigLoader
{
  /**
   * @return array<string, mixed>
   */
  public static function load(string $workingDirectory, bool $production = false, ?ApplicationPaths $paths = null): array
  {
    $configDirectory = Paths::join(trim($workingDirectory), 'config');
    $filenames = ['default.php', 'auth.php'];

    if ($production) {
      $filenames[] = 'production.php';
    }

    $filenames[] = 'local.php';
    $filenames[] = 'secure.php';
    $config = [];
    $readFragment = static fn (string $filename): mixed => require $filename;

    foreach ($filenames as $filename) {
      $path = $paths?->resolveConfigurationFile($filename) ?? Paths::join($configDirectory, $filename);

      if (!is_file($path)) {
        continue;
      }

      $fragment = $readFragment($path);

      if (!is_array($fragment)) {
        throw new ConfigurationException("Configuration file must return an array: {$path}");
      }

      $config = array_replace_recursive($config, $fragment);
    }

    return $config;
  }
}
