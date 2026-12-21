<?php

declare(strict_types=1);

namespace Assegai\Core\Development;

use Assegai\Core\ApplicationPaths;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** Native, bounded development transport. It never reads or writes application code. */
final readonly class ReloadState
{
  private string $filename;

  public function __construct(public ApplicationPaths|ReloadStatePaths $paths, public ReloadOptions $options)
  {
    if ($paths instanceof ApplicationPaths && !$paths->hasExplicitStateDirectory) {
      throw new InvalidArgumentException('Development reload requires explicitly selected state outside application code.');
    }
    $this->filename = $paths->stateDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $options->stateFile);
    foreach ([$paths->applicationRoot, $paths->runtimeRoot] as $root) {
      if (self::isWithinDirectory($paths->stateDirectory, $root) || self::isWithinDirectory($this->filename, $root)) {
        throw new InvalidArgumentException('Development reload state must remain outside application and runtime code.');
      }
    }
    $this->checkPath();
  }

  /**
   * Proves this configured instance, independently of a mutable publication marker.
   * @return array{schema: int, applicationId: string, sessionId: string, instanceId: string, applicationRootId: string,
   *   selectionIdentity: string, bundleSetId: string, published: array{selectionIdentity: string, bundleSetId: string}|null}
   */
  public function probe(?int $now = null): array
  {
    $publication = $this->read($now ?? time());
    $published = null;
    if ($publication !== null && $publication['instanceId'] === $this->options->instanceId
      && $publication['snapshot']->getIdentity() === $this->options->initial->getIdentity()) {
      $published = ['selectionIdentity' => $publication['snapshot']->version, 'bundleSetId' => $publication['snapshot']->bundleSetId];
    }
    return [
      'schema' => 1,
      'applicationId' => $this->options->applicationId,
      'sessionId' => $this->options->sessionId,
      'instanceId' => $this->options->instanceId,
      'applicationRootId' => hash('sha256', $this->paths->runtimeRoot),
      'selectionIdentity' => $this->options->initial->version,
      'bundleSetId' => $this->options->initial->bundleSetId,
      'published' => $published,
    ];
  }

  /** Publish only after the supervisor verifies this instance and its immutable assets. */
  public function publishSuccess(?int $now = null): void
  {
    $this->write(ReloadAction::Publish, $now ?? time());
  }

  /** Heartbeats cannot introduce a success or replace another instance's successful selection. */
  public function recordHeartbeat(?int $now = null): bool
  {
    return $this->write(ReloadAction::Heartbeat, $now ?? time());
  }

  /** @deprecated Use recordHeartbeat() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public function heartbeat(?int $now = null): bool
  {
    return $this->recordHeartbeat($now);
  }

  /** Deactivate only this instance's current success; an older writer cannot stop its replacement. */
  public function deactivate(?int $now = null): bool
  {
    return $this->write(ReloadAction::Deactivate, $now ?? time());
  }

  /** @return array{instanceId: string, snapshot: ReloadSnapshot}|null */
  private function read(int $now): ?array
  {
    try {
      $document = $this->readDocument();
      if ($document === null || !$this->owns($document)
        || count($document) !== 6 || ($document['schema'] ?? null) !== 1
        || !is_int($document['updatedAt'] ?? null) || !is_int($document['expiresAt'] ?? null)
        || $document['updatedAt'] > $now || $document['expiresAt'] <= $now
        || $document['expiresAt'] <= $document['updatedAt']
        || $document['expiresAt'] - $document['updatedAt'] > $this->options->maxAgeSeconds
        || !is_array($document['success'] ?? null)) {
        return null;
      }
      $success = $document['success'];
      if (count($success) !== 3 || !is_string($success['instanceId'] ?? null)
        || preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $success['instanceId']) !== 1) {
        return null;
      }
      $snapshot = ReloadSnapshot::createFromArray(['version' => $success['version'] ?? null, 'bundles' => $success['bundles'] ?? null]);
      return ['instanceId' => $success['instanceId'], 'snapshot' => $snapshot];
    } catch (InvalidArgumentException | JsonException | RuntimeException) {
      return null;
    }
  }

  /** @return array<string, mixed>|null */
  private function readDocument(): ?array
  {
    $this->checkPath();
    if (!file_exists($this->filename)) {
      return null;
    }
    if (!is_file($this->filename)) {
      throw new RuntimeException('Development reload state must be a regular file.');
    }
    $stream = @fopen($this->filename, 'rb');
    if ($stream === false) {
      throw new RuntimeException('Development reload state is not readable.');
    }
    try {
      $contents = stream_get_contents($stream, ReloadSnapshot::MAX_BYTES + 1);
    } finally {
      fclose($stream);
    }
    if ($contents === false || strlen($contents) > ReloadSnapshot::MAX_BYTES) {
      throw new RuntimeException('Development reload state exceeds its bounded payload.');
    }
    $document = json_decode($contents, true, depth: 8, flags: JSON_THROW_ON_ERROR);
    if (!is_array($document)) {
      throw new RuntimeException('Development reload state must contain an object.');
    }
    return $document;
  }

  /** @param array<string, mixed> $document */
  private function owns(array $document): bool
  {
    return ($document['applicationId'] ?? null) === $this->options->applicationId
      && ($document['sessionId'] ?? null) === $this->options->sessionId;
  }

  private function write(ReloadAction $action, int $now): bool
  {
    if ($now < 1 || $now > PHP_INT_MAX - $this->options->maxAgeSeconds) {
      throw new InvalidArgumentException('Development publication time must be a positive Unix timestamp.');
    }
    $this->checkPath(create: true);
    $lockFile = $this->filename . '.lock';
    if (is_link($lockFile) || (file_exists($lockFile) && !is_file($lockFile))) {
      throw new RuntimeException('Development reload lock must be a regular file.');
    }
    $lock = @fopen($lockFile, 'c');
    if ($lock === false) {
      throw new RuntimeException('Development reload lock could not be opened.');
    }
    try {
      if (!flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Development reload state is already being updated by another writer.');
      }
      $existing = $this->readDocument();
      if ($existing !== null && !$this->owns($existing)) {
        throw new RuntimeException('Development reload state belongs to a different application or session.');
      }
      if ($action !== ReloadAction::Publish) {
        $current = $this->read($now);
        if ($current === null || $current['instanceId'] !== $this->options->instanceId
          || $current['snapshot']->getIdentity() !== $this->options->initial->getIdentity()) {
          return false;
        }
      }
      $document = [
        'schema' => 1,
        'applicationId' => $this->options->applicationId,
        'sessionId' => $this->options->sessionId,
        'updatedAt' => $now,
        'expiresAt' => $action === ReloadAction::Deactivate ? $now : $now + $this->options->maxAgeSeconds,
        'success' => ['instanceId' => $this->options->instanceId, ...$this->options->initial->toArray()],
      ];
      $contents = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      if (strlen($contents) > ReloadSnapshot::MAX_BYTES) {
        throw new RuntimeException('Development reload state exceeds the 16 KiB limit.');
      }
      $this->replace($contents);
      return true;
    } finally {
      flock($lock, LOCK_UN);
      fclose($lock);
    }
  }

  private function replace(string $contents): void
  {
    $temporary = dirname($this->filename) . '/.reload-' . bin2hex(random_bytes(16));
    $stream = @fopen($temporary, 'xb');
    if ($stream === false) {
      throw new RuntimeException('Development reload state could not be staged.');
    }
    try {
      chmod($temporary, 0600);
      if (fwrite($stream, $contents) !== strlen($contents) || !fflush($stream)) {
        throw new RuntimeException('Development reload state could not be written completely.');
      }
      fclose($stream);
      $stream = null;
      $this->checkPath();
      if (!rename($temporary, $this->filename)) {
        throw new RuntimeException('Development reload state could not be published.');
      }
    } finally {
      if (is_resource($stream)) {
        fclose($stream);
      }
      if (is_file($temporary)) {
        unlink($temporary);
      }
    }
  }

  private function checkPath(bool $create = false): void
  {
    clearstatcache(true, $this->paths->stateDirectory);
    if (is_link($this->paths->stateDirectory) || realpath($this->paths->stateDirectory) !== $this->paths->stateDirectory) {
      throw new RuntimeException('The selected development state directory is no longer bound to its original location.');
    }
    $path = $this->paths->stateDirectory;
    $segments = explode('/', $this->options->stateFile);
    foreach ($segments as $index => $segment) {
      $path .= DIRECTORY_SEPARATOR . $segment;
      clearstatcache(true, $path);
      if (is_link($path)) {
        throw new RuntimeException('Development reload paths must not traverse symbolic links.');
      }
      if ($index === count($segments) - 1) {
        continue;
      }
      if ($create && !is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
        throw new RuntimeException('Development reload state directory could not be created.');
      }
      if (file_exists($path) && !is_dir($path)) {
        throw new RuntimeException('Development reload state ancestors must be directories.');
      }
    }
  }

  private static function isWithinDirectory(string $path, string $directory): bool
  {
    if (PHP_OS_FAMILY === 'Windows') {
      $path = strtolower($path);
      $directory = strtolower($directory);
    }
    return $path === $directory || str_starts_with($path, rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
  }
}
