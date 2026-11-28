<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Sessions;

use Assegai\Core\ApplicationPaths;
use Assegai\Core\Exceptions\ConfigurationException;

/** Allocates a separate store for the native PHP files session handler. */
final class IsolatedSessionDirectory
{
  public static function resolve(ApplicationPaths $paths, string $namespace): string
  {
    if (session_module_name() !== 'files') {
      throw new ConfigurationException('Isolated sessions require PHP’s files session handler.');
    }
    if (!$paths->hasExplicitStateDirectory) {
      throw new ConfigurationException('Isolated sessions require an explicit private application state directory.');
    }
    foreach ([$paths->applicationRoot, $paths->runtimeRoot] as $root) {
      if ($paths->stateDirectory === $root || str_starts_with($paths->stateDirectory, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        throw new ConfigurationException('The isolated session state directory must be outside the application and runtime roots.');
      }
    }
    if (str_contains($paths->stateDirectory, ';') || realpath($paths->stateDirectory) !== $paths->stateDirectory) {
      throw new ConfigurationException('The isolated session state directory must be a canonical local directory.');
    }
    $stateMode = fileperms($paths->stateDirectory);
    if ($stateMode === false || ($stateMode & 0022) !== 0) {
      throw new ConfigurationException('Only the application owner may write to the session state directory.');
    }

    $parent = $paths->stateDirectory . DIRECTORY_SEPARATOR . 'sessions';
    $directory = $parent . DIRECTORY_SEPARATOR . 'host-' . $namespace;
    foreach ([$parent, $directory] as $path) {
      if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
        throw new ConfigurationException('The isolated session directory could not be created.');
      }
      if (is_link($path) || realpath($path) !== $path) {
        throw new ConfigurationException('The isolated session directory must be a canonical local directory.');
      }
      $mode = fileperms($path);
      if ($mode === false || ($mode & 0022) !== 0) {
        throw new ConfigurationException('Only the application owner may write to the session directories.');
      }
    }
    $mode = fileperms($directory);
    if ($mode === false || ($mode & 0077) !== 0 || !is_writable($directory)) {
      throw new ConfigurationException('The isolated session directory must be private and writable.');
    }

    return $directory;
  }
}
