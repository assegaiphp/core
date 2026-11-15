<?php

declare(strict_types=1);

namespace Assegai\Core\Development;

use InvalidArgumentException;

/** Explicit native launch context; it never infers development mode from writable paths. */
final readonly class ReloadOptions
{
  public string $endpoint;

  public function __construct(
    public string $applicationId,
    public string $sessionId,
    public string $instanceId,
    public string $stateFile,
    public ReloadSnapshot $initial,
    ?string $endpoint = null,
    public int $pollIntervalMs = 1000,
    public int $maxAgeSeconds = 30,
  ) {
    foreach ([$applicationId, $sessionId, $instanceId] as $id) {
      if (preg_match(ReloadSnapshot::IDENTIFIER_PATTERN, $id) !== 1) {
        throw new InvalidArgumentException('Development launch identities must be bounded identifiers.');
      }
    }
    foreach ([$sessionId, $instanceId] as $id) {
      if (preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $id) !== 1) {
        throw new InvalidArgumentException('Development session and instance identities must be 16–128 token characters.');
      }
    }
    if ($stateFile === '' || strlen($stateFile) > 1024 || str_starts_with($stateFile, '/')
      || preg_match('~[\\\\:\x00-\x1f\x7f]~', $stateFile)) {
      throw new InvalidArgumentException('Development stateFile must be a contained relative filename.');
    }
    foreach (explode('/', $stateFile) as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..') {
        throw new InvalidArgumentException('Development stateFile must not contain empty or dot segments.');
      }
    }
    $endpoint ??= '/_assegai/development/reload/' . rawurlencode($sessionId);
    if (strlen($endpoint) > 512 || preg_match('~\A/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\z~', $endpoint) !== 1) {
      throw new InvalidArgumentException('The development endpoint must be an exact local URL path.');
    }
    if ($pollIntervalMs < 250 || $pollIntervalMs > 5000 || $maxAgeSeconds < 1 || $maxAgeSeconds > 60) {
      throw new InvalidArgumentException('Development polling must be 250–5000 ms and state lifetime 1–60 seconds.');
    }
    $this->endpoint = $endpoint;
  }
}
