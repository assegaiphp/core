<?php

namespace Assegai\Core\Config;

use Assegai\Core\ApplicationPaths;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Config;
use Assegai\Core\Enumerations\EnvironmentType;
use Assegai\Core\Runtimes\RuntimeContext;
use Assegai\Core\Util\Paths;
use Assegai\Util\Path;
use LogicException;

/**
 * The project configuration.
 *
 * @package Assegai\Core\Config
 */
#[Injectable]
class AppConfig extends AbstractConfig
{
  private readonly string $workingDirectory;

  public function __construct(?string $workingDirectory = null, ?ApplicationPaths $paths = null)
  {
    $paths ??= $workingDirectory === null ? Paths::resolveApplicationPaths() : null;
    $workingDirectory ??= $paths?->applicationRoot;
    $workingDirectory ??= Paths::getWorkingDirectory();
    $this->workingDirectory = realpath($workingDirectory) ?: $workingDirectory;
    parent::__construct($paths);
  }

  public function getWorkingDirectory(): string
  {
    return $this->workingDirectory;
  }

  /** @return array<string, mixed> */
  public function toArray(): array
  {
    return $this->config;
  }

  /**
   * Returns a detached view of the active application's request configuration.
   * This never loads fragments or falls back to another application's globals.
   */
  public static function resolveCurrent(): self
  {
    $config = RuntimeContext::get(self::class);
    if (!$config instanceof self) {
      throw new LogicException('Application configuration is only available inside an App request scope.');
    }
    return clone $config;
  }

  /** @deprecated Use resolveCurrent() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function current(): self
  {
    return self::resolveCurrent();
  }

  /**
   * @inheritDoc
   */
  public function load(): void
  {
    $this->config = ApplicationConfigLoader::load(
      $this->getWorkingDirectory(),
      Config::getEnvironment() === EnvironmentType::PRODUCTION,
      $this->applicationPaths,
    );
  }

  /**
   * @inheritDoc
   */
  public function getConfigFilename(): string
  {
    if ($this->applicationPaths !== null) {
      foreach (['default.php', 'local.php', 'dev.php', 'secure.php'] as $filename) {
        $path = $this->applicationPaths->resolveConfigurationFile($filename);
        if (is_file($path)) {
          return $path;
        }
      }
      return $this->applicationPaths->resolveConfigurationFile('default.php');
    }
    $configDirectory = Path::join($this->getWorkingDirectory(), 'config');
    $possibleConfigFilenames = ['default.php', 'local.php', 'dev.php', 'secure.php'];
    $configFilename = Path::join($configDirectory, 'default.php');

    foreach ($possibleConfigFilenames as $filename) {
      $configPath = Path::join($configDirectory, $filename);

      if (file_exists($configPath)) {
        $configFilename = $configPath;
        break;
      }
    }

    return $configFilename;
  }
}
