<?php

declare(strict_types=1);

namespace Assegai\Core\Development;

use InvalidArgumentException;
use Assegai\Core\Http\Requests\Request;

/** The successful application and immutable managed assets selected for one launch. */
final readonly class ReloadSnapshot
{
  public const int MAX_BYTES = 16384;
  public const string IDENTIFIER_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/';

  /** @var array<string, array{url: string, sha256: string}> */
  public array $bundles;
  public string $bundleSetId;

  /** @param array<array-key, mixed> $bundles Untrusted managed source URL to immutable bundle data. */
  public function __construct(public string $version, array $bundles = [])
  {
    if (preg_match(self::IDENTIFIER_PATTERN, $version) !== 1) {
      throw new InvalidArgumentException('The selected development version must be a bounded identifier.');
    }
    $validated = [];
    $contents = [];
    foreach ($bundles as $source => $bundle) {
      if (!is_string($source) || !self::isLocalUrl($source) || !is_array($bundle)
        || count($bundle) !== 2 || !isset($bundle['url'], $bundle['sha256'])
        || !is_string($bundle['url']) || !is_string($bundle['sha256'])
        || preg_match('/\A[a-f0-9]{64}\z/', $bundle['sha256']) !== 1
        || !self::isLocalUrl($bundle['url'], $bundle['sha256'])) {
        throw new InvalidArgumentException('Managed development bundles require local URLs and SHA-256 content identities.');
      }
      $path = rawurldecode(explode('?', $bundle['url'], 2)[0]);
      if (isset($contents[$path]) && $contents[$path] !== $bundle['sha256']) {
        throw new InvalidArgumentException('One selected public resource cannot have conflicting content identities.');
      }
      $contents[$path] = $bundle['sha256'];
      $validated[$source] = ['url' => $bundle['url'], 'sha256' => $bundle['sha256']];
    }
    ksort($validated, SORT_STRING);
    $this->bundles = $validated;
    $encoded = json_encode($validated, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $this->bundleSetId = hash('sha256', $encoded);
    if (strlen(json_encode($this->toArray(), JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
      throw new InvalidArgumentException('The selected development snapshot exceeds the 16 KiB limit.');
    }
  }

  /** @param array<string, mixed> $data */
  public static function createFromArray(array $data): self
  {
    if (count($data) !== 2 || !isset($data['version'], $data['bundles'])
      || !is_string($data['version']) || !is_array($data['bundles'])) {
      throw new InvalidArgumentException('A development snapshot requires only version and bundles.');
    }
    return new self($data['version'], $data['bundles']);
  }

  /**
   * @deprecated Use createFromArray() instead. Scheduled for removal in Assegai Core 0.13.0.
   * @param array<string, mixed> $data
   */
  public static function fromArray(array $data): self
  {
    return static::createFromArray($data);
  }

  /** @return array{version: string, bundles: array<string, array{url: string, sha256: string}>} */
  public function toArray(): array
  {
    return ['version' => $this->version, 'bundles' => $this->bundles];
  }

  /** @return array{version: string, bundleSetId: string} */
  public function getIdentity(): array
  {
    return ['version' => $this->version, 'bundleSetId' => $this->bundleSetId];
  }

  /**
   * @deprecated Use getIdentity() instead. Scheduled for removal in Assegai Core 0.13.0.
   * @return array{version: string, bundleSetId: string}
   */
  public function identity(): array
  {
    return $this->getIdentity();
  }

  public function resolveBundleUrl(string $source): string
  {
    return $this->bundles[$source]['url'] ?? $source;
  }

  /** @deprecated Use resolveBundleUrl() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public function bundleUrl(string $source): string
  {
    return $this->resolveBundleUrl($source);
  }

  public function resolveStylesheetUrl(string $scriptUrl): ?string
  {
    foreach ($this->bundles as $source => $bundle) {
      if ($bundle['url'] === $scriptUrl && str_ends_with($source, '.js')) {
        return $this->bundles[substr($source, 0, -3) . '.css']['url'] ?? null;
      }
    }
    return null;
  }

  /** @deprecated Use resolveStylesheetUrl() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public function stylesheetUrl(string $scriptUrl): ?string
  {
    return $this->resolveStylesheetUrl($scriptUrl);
  }

  public function resolveResourcePath(string $url): ?string
  {
    foreach ($this->bundles as $bundle) {
      if ($bundle['url'] === $url) {
        return rawurldecode(explode('?', $url, 2)[0]);
      }
    }
    return null;
  }

  /** @deprecated Use resolveResourcePath() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public function resourcePath(string $url): ?string
  {
    return $this->resolveResourcePath($url);
  }

  public function acceptsAssetRequest(string $uri): bool
  {
    $path = Request::decodePathFromUri($uri);
    $query = parse_url($uri, PHP_URL_QUERY);
    foreach ($this->bundles as $bundle) {
      if ($path === Request::decodePathFromUri($bundle['url'])) {
        return $query === null || $query === 'v=' . $bundle['sha256'];
      }
    }
    return true;
  }

  private static function isLocalUrl(string $url, ?string $sha256 = null): bool
  {
    if (strlen($url) > 2048 || !str_starts_with($url, '/') || str_starts_with($url, '//')
      || strpbrk($url, "\\#") !== false || preg_match('/[\x00-\x20\x7f]/', $url)) {
      return false;
    }
    $parts = explode('?', $url, 2);
    if (($sha256 === null && count($parts) !== 1)
      || ($sha256 !== null && ($parts[1] ?? null) !== 'v=' . $sha256)) {
      return false;
    }
    $decoded = rawurldecode($parts[0]);
    if (str_contains($decoded, '\\') || preg_match('/[\x00-\x1f\x7f]/', $decoded)) {
      return false;
    }
    foreach (explode('/', substr($decoded, 1)) as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..') {
        return false;
      }
    }
    return true;
  }
}
