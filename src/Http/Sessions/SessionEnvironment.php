<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Sessions;

/** PHP session settings and process data that a host-scoped request temporarily owns. */
final readonly class SessionEnvironment
{
  /** @param array<string, string> $settings */
  private function __construct(private array $settings, private string $id, private bool $hasData, private mixed $data)
  {
  }

  public static function capture(): self
  {
    $settings = [];
    foreach ([
      'name', 'save_path', 'cache_limiter', 'cache_expire', 'cookie_path', 'cookie_domain',
      'cookie_lifetime', 'cookie_secure', 'cookie_httponly', 'cookie_samesite', 'use_cookies',
      'use_only_cookies', 'use_strict_mode',
    ] as $setting) {
      $key = "session.$setting";
      $settings[$key] = (string) ini_get($key);
    }
    return new self($settings, (string) session_id(), array_key_exists('_SESSION', $GLOBALS), $GLOBALS['_SESSION'] ?? null);
  }

  public function restore(): void
  {
    foreach ($this->settings as $key => $value) {
      if (ini_get($key) !== $value) {
        ini_set($key, $value);
      }
    }
    session_id($this->id);
    if ($this->hasData) {
      $_SESSION = $this->data;
    } else {
      unset($_SESSION);
    }
  }
}
