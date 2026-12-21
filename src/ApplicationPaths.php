<?php

declare(strict_types=1);

namespace Assegai\Core;

use Dotenv\Dotenv;
use Assegai\Core\Config\ProjectConfig;
use InvalidArgumentException;

/**
 * Bootstrap-time filesystem locations for one application.
 *
 * Configuration and resources are read-only inputs. State is owned by the
 * deployment and must survive replacement of the generated application.
 */
final readonly class ApplicationPaths
{
  public string $applicationRoot;
  public string $runtimeRoot;
  public string $sourceDirectory;
  public string $configurationDirectory;
  public string $secretsDirectory;
  public string $stateDirectory;
  public string $composerDirectory;
  public ?string $environmentFile;
  public bool $hasExplicitStateDirectory;

  /** Explicit runtime and source directories select generated resources without relocating project configuration. */
  public function __construct(
    string $applicationRoot,
    ?string $configurationDirectory = null,
    ?string $secretsDirectory = null,
    ?string $stateDirectory = null,
    ?string $composerDirectory = null,
    ?string $environmentFile = '.env',
    public bool $readOnly = true,
    ?string $sourceDirectory = null,
    ?string $runtimeRoot = null,
  ) {
    $root = realpath(self::resolveAbsolutePath($applicationRoot));
    if ($root === false || !is_dir($root)) {
      throw new InvalidArgumentException('The application root must be an existing directory.');
    }
    $this->applicationRoot = $root;
    $this->runtimeRoot = self::resolveDirectory($runtimeRoot, $root);
    $this->configurationDirectory = self::resolveDirectory($configurationDirectory, "$root/config");
    $this->secretsDirectory = self::resolveDirectory($secretsDirectory, $this->configurationDirectory);
    $this->stateDirectory = self::resolveDirectory($stateDirectory, $root);
    $this->composerDirectory = self::resolveDirectory($composerDirectory, $root);
    $this->hasExplicitStateDirectory = $stateDirectory !== null;
    $this->environmentFile = $environmentFile === null ? null : self::resolveAbsolutePath($environmentFile, $root);
    $this->sourceDirectory = $sourceDirectory === null
      ? ProjectConfig::resolveSourceDirectory($root)
      : self::resolveDirectory($sourceDirectory, "$root/src");
  }

  /** Load only the selected file. Null explicitly selects a process-environment-only application. */
  public function loadEnvironment(bool $required = true): void
  {
    if ($this->environmentFile === null) {
      return;
    }
    $dotenv = Dotenv::createImmutable(dirname($this->environmentFile), basename($this->environmentFile));
    $required ? $dotenv->load() : $dotenv->safeLoad();
  }

  public function resolveConfigurationFile(string $name): string
  {
    $directory = in_array($name, ['local.php', 'secure.php'], true)
      ? $this->secretsDirectory
      : $this->configurationDirectory;
    return $directory . DIRECTORY_SEPARATOR . $name;
  }

  /** @deprecated Use resolveConfigurationFile() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public function configurationFile(string $name): string
  {
    return $this->resolveConfigurationFile($name);
  }

  private static function resolveDirectory(?string $selected, string $default): string
  {
    if ($selected === null) {
      return $default;
    }
    $path = self::resolveAbsolutePath($selected);
    $resolved = realpath($path);
    if ($resolved === false || !is_dir($resolved)) {
      throw new InvalidArgumentException('Explicit application directories must already exist.');
    }
    return $resolved;
  }

  private static function resolveAbsolutePath(string $path, ?string $base = null): string
  {
    if ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path) === 1 || str_contains($path, '://')) {
      throw new InvalidArgumentException('Application paths must be local filesystem paths.');
    }
    $absolute = str_starts_with($path, DIRECTORY_SEPARATOR)
      || str_starts_with($path, '//')
      || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1;
    if (!$absolute && $base !== null) {
      $path = $base . DIRECTORY_SEPARATOR . $path;
    } elseif (!$absolute) {
      throw new InvalidArgumentException('Explicit application directories must use absolute paths.');
    }
    return $path;
  }
}
