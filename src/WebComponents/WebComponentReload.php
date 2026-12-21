<?php

declare(strict_types=1);

namespace Assegai\Core\WebComponents;

use Assegai\Core\ApplicationPaths;
use Assegai\Core\Environment;
use DateTimeImmutable;
use InvalidArgumentException;

/** Shared filesystem and HTTP contract for the ordinary Web Component watcher. */
final class WebComponentReload
{
  public const string ENDPOINT = '/_assegai/development/web-components';
  public const string LAUNCH_ENV = 'ASSEGAI_WC_HOT_RELOAD';
  public const string STATE_ENV = 'ASSEGAI_WC_STATE_DIR';
  private const string GROUP_PATTERN = '[a-z][a-z0-9-]{0,127}';
  private const int MAX_MARKER_BYTES = 4096;

  public static function isLaunched(): bool
  {
    return getenv(self::LAUNCH_ENV, local_only: true) === '1'
      && (Environment::isDev() || Environment::isLocal() || Environment::isTest());
  }

  /** Null identifies the aggregate endpoint. False means the route belongs to the application. */
  public static function resolveGroupForEndpoint(string $path): string|false|null
  {
    if ($path === self::ENDPOINT) {
      return null;
    }
    return preg_match('~\A' . self::ENDPOINT . '/groups/(' . self::GROUP_PATTERN . ')\z~', $path, $matches) === 1
      ? $matches[1]
      : false;
  }

  /** @deprecated Use resolveGroupForEndpoint() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function groupForEndpoint(string $path): string|false|null
  {
    return self::resolveGroupForEndpoint($path);
  }

  /**
   * Returns the private destination for the writer. The writer owns directory
   * creation and atomic replacement of the marker.
   */
  public static function resolveStateFilename(ApplicationPaths $paths, ?string $group = null): string
  {
    if ($group !== null && preg_match('~\A' . self::GROUP_PATTERN . '\z~', $group) !== 1) {
      throw new InvalidArgumentException('Invalid Web Component group name.');
    }
    $selection = getenv(self::STATE_ENV, local_only: true);
    if ($selection === false && !$paths->hasExplicitStateDirectory) {
      throw new InvalidArgumentException('Web Component reload requires an explicit private state directory.');
    }
    $state = $selection === false ? $paths->stateDirectory : $selection;
    $isAbsolute = DIRECTORY_SEPARATOR === '/'
      ? str_starts_with($state, '/')
      : preg_match('~\A(?:[A-Za-z]:[\\\\/]|[\\\\/]{2}[^\\\\/]+[\\\\/][^\\\\/]+)~', $state) === 1;
    if (!$isAbsolute || preg_match('/[\x00-\x1f\x7f]/', $state) === 1 || str_contains($state, '://')) {
      throw new InvalidArgumentException('The Web Component state directory must be an absolute local path.');
    }
    clearstatcache(true, $state);
    if (realpath($state) !== $state || !is_dir($state)) {
      throw new InvalidArgumentException('The Web Component state directory must exist and be canonical.');
    }
    foreach ([$paths->applicationRoot, $paths->runtimeRoot] as $root) {
      // Check both the configured location and a public directory that resolves through an alias.
      $public = $root . DIRECTORY_SEPARATOR . 'public';
      foreach (array_unique([$public, realpath($public) ?: $public]) as $path) {
        if (self::isWithin($state, $path) || self::isWithin($path, $state)) {
          throw new InvalidArgumentException('Web Component reload state must be separate from public directories.');
        }
      }
    }
    $filename = $state;
    foreach (['web-components', ...($group === null ? [] : ['groups', $group]), 'wc-hot-reload.json'] as $segment) {
      $filename .= DIRECTORY_SEPARATOR . $segment;
      clearstatcache(true, $filename);
      if (is_link($filename)) {
        throw new InvalidArgumentException('Web Component reload state cannot use symbolic links.');
      }
    }
    return $filename;
  }

  /** @deprecated Use resolveStateFilename() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function stateFilename(ApplicationPaths $paths, ?string $group = null): string
  {
    return self::resolveStateFilename($paths, $group);
  }

  /** @return array{active: true, version: string}|null */
  public static function read(ApplicationPaths $paths, ?string $group = null): ?array
  {
    try {
      $filename = self::resolveStateFilename($paths, $group);
    } catch (InvalidArgumentException) {
      return null;
    }
    if (!is_file($filename)) {
      return null;
    }
    $contents = @file_get_contents($filename, length: self::MAX_MARKER_BYTES + 1);
    if ($contents === false || strlen($contents) > self::MAX_MARKER_BYTES) {
      return null;
    }
    $marker = json_decode($contents, true, depth: 4);
    if (!is_array($marker) || ($marker['active'] ?? null) !== true
      || !is_string($marker['version'] ?? null) || preg_match('/\A[A-Za-z0-9._-]{1,128}\z/', $marker['version']) !== 1
      || !is_string($marker['expiresAt'] ?? null)
      || preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d\z/', $marker['expiresAt']) !== 1) {
      return null;
    }
    $expiresAt = DateTimeImmutable::createFromFormat(DATE_ATOM, $marker['expiresAt']);
    if ($expiresAt === false || $expiresAt->format(DATE_ATOM) !== $marker['expiresAt'] || $expiresAt->getTimestamp() <= time()) {
      return null;
    }
    return ['active' => true, 'version' => $marker['version']];
  }

  private static function isWithin(string $path, string $root): bool
  {
    if ($path === $root || str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
      return true;
    }
    $rootStat = @stat($root);
    if ($rootStat === false) {
      return false;
    }
    do {
      $pathStat = @stat($path);
      if ($pathStat !== false && $pathStat['dev'] === $rootStat['dev'] && $pathStat['ino'] === $rootStat['ino']) {
        return true;
      }
      $parent = dirname($path);
      if ($parent === $path) {
        return false;
      }
      $path = $parent;
    } while (true);
  }
}
