<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Sessions;

use Assegai\Core\Exceptions\ConfigurationException;

/** Selects a session policy from an exact map of normalized request hosts. */
final readonly class SessionPolicy
{
  /** @param array<string, mixed> $options */
  private function __construct(public array $options, public ?string $namespace = null)
  {
  }

  public function isEnabled(): bool
  {
    return ($this->options['enabled'] ?? true) !== false;
  }

  /** @param array<string, mixed> $defaults */
  public static function resolve(array $defaults, string $host, string $defaultCookieName): self
  {
    $hosts = $defaults['hosts'] ?? [];
    unset($defaults['hosts']);
    if (!is_array($hosts) || count($hosts) > 64) {
      throw new ConfigurationException('Session hosts must be a map of at most 64 exact hostnames.');
    }

    $names = [strtolower($defaultCookieName) => true];
    $namespaces = [];
    $selected = new self($defaults);
    foreach ($hosts as $hostname => $options) {
      if (!is_string($hostname) || strlen($hostname) > 253
        || !preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $hostname)
        || !is_array($options) || (isset($options['enabled']) && !is_bool($options['enabled']))) {
        throw new ConfigurationException('Session policies require exact lowercase hostnames and valid options.');
      }

      if (($options['enabled'] ?? true) === false) {
        if ($host === $hostname) {
          $selected = new self($options);
        }
        continue;
      }

      $name = $options['name'] ?? null;
      $namespace = $options['namespace'] ?? null;
      if (!is_string($name) || !preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/', $name)
        || isset($names[strtolower($name)]) || !is_string($namespace)
        || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $namespace) || isset($namespaces[$namespace])) {
        throw new ConfigurationException('Each isolated session host requires a unique cookie name and namespace.');
      }
      if (($options['cookieDomain'] ?? '') !== '' || ($options['cookie_domain'] ?? '') !== '') {
        throw new ConfigurationException('Isolated session cookies must be host-only.');
      }

      $names[strtolower($name)] = true;
      $namespaces[$namespace] = true;
      if ($host === $hostname) {
        $selected = new self($options, $namespace);
      }
    }
    return $selected;
  }
}
