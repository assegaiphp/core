<?php

namespace Assegai\Core\WebComponents;

use Assegai\Core\ApplicationPaths;
use Assegai\Core\Util\Paths;
use Assegai\Core\Development\ReloadSnapshot;
use InvalidArgumentException;

/**
 * A lazy, project-bound rendering snapshot. Create a new instance for each request.
 */
final class WebComponentConfiguration
{
    public readonly string $workingDirectory;

    /** @var array<string, mixed> */
    private readonly array $overrides;
    private bool $resolved = false;
    private bool $bundleEnabled = true;
    private bool $hotReloadEnabled = true;
    private ?string $bundleUrl = null;
    private int $pollInterval = WebComponentSupport::DEFAULT_HOT_RELOAD_INTERVAL;
    /** @var array<array-key, mixed> */
    private array $groups = [];
    /** @var array<string, array{active: true, version: string}|null> */
    private array $watchStates = [];

    public function __construct(
        string $workingDirectory,
        mixed $overrides = [],
        private readonly ?ReloadSnapshot $development = null,
        private readonly ?string $runtimeRoot = null,
        private readonly ?ApplicationPaths $paths = null,
    )
    {
        $this->workingDirectory = realpath($workingDirectory) ?: $workingDirectory;
        if (!is_array($overrides)) {
            throw new InvalidArgumentException('Application webComponents configuration must be an array.');
        }
        self::validateOverrides($overrides);
        $this->overrides = $overrides;
    }

    public function getBundleUrl(): ?string
    {
        $this->resolve();
        return $this->bundleUrl;
    }

    public function isBundleEnabled(): bool
    {
        $this->resolve();
        return $this->bundleEnabled;
    }

    public function isHotReloadEnabled(): bool
    {
        $this->resolve();
        return $this->hotReloadEnabled;
    }

    /** @return array{bundleUrl: ?string, interval: int, markerUrl: string}|null */
    public function getHotReloadState(): ?array
    {
        if ($this->getWatchState() === null) {
            return null;
        }
        return [
            'bundleUrl' => $this->bundleUrl,
            'interval' => $this->pollInterval,
            'markerUrl' => WebComponentReload::ENDPOINT,
        ];
    }

    /** @return array{active: true, version: string}|null */
    public function getWatchState(?string $group = null): ?array
    {
        if ($this->development !== null || $this->paths === null || !WebComponentReload::isLaunched()) {
            return null;
        }
        $this->resolve();
        if (!$this->hotReloadEnabled || ($group !== null && !isset($this->groups[$group]))) {
            return null;
        }
        $key = $group ?? '';
        if (!array_key_exists($key, $this->watchStates)) {
            $this->watchStates[$key] = WebComponentReload::read($this->paths, $group);
        }
        return $this->watchStates[$key];
    }

    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }

        $config = array_replace_recursive($this->loadWorkspaceConfig(), $this->overrides);
        $this->bundleEnabled = ($config['enabled'] ?? true) !== false;
        $this->hotReloadEnabled = ($config['hotReload']['enabled'] ?? true) !== false;
        $this->bundleUrl = $this->resolveBundleUrl($config);
        $interval = $config['hotReload']['pollInterval'] ?? WebComponentSupport::DEFAULT_HOT_RELOAD_INTERVAL;
        $this->pollInterval = is_int($interval) && $interval > 0 ? $interval : WebComponentSupport::DEFAULT_HOT_RELOAD_INTERVAL;
        $this->groups = is_array($config['groups'] ?? null) ? $config['groups'] : [];
        $this->resolved = true;
    }

    /** @return array<string, mixed> */
    private function loadWorkspaceConfig(): array
    {
        $config = self::readJson(Paths::join($this->workingDirectory, 'assegai.json'));
        return is_array($config['webComponents'] ?? null) ? $config['webComponents'] : [];
    }

    /** @param array<string, mixed> $config */
    private function resolveBundleUrl(array $config): ?string
    {
        if (($config['enabled'] ?? null) === false) {
            return null;
        }

        $url = self::normalizePublicUrl($config['bundleUrl'] ?? $config['bundlePath'] ?? $config['output'] ?? null)
            ?? WebComponentSupport::DEFAULT_BUNDLE_URL;

        $url = $this->development?->resolveBundleUrl($url) ?? $url;
        $publicUrl = $this->development?->resolveResourcePath($url) ?? $url;

        return filter_var($url, FILTER_VALIDATE_URL) || is_file($this->resolvePublicPath($publicUrl)) ? $url : null;
    }

    /** @return array<string, mixed> */
    private static function readJson(string $filename): array
    {
        if (!is_file($filename)) {
            return [];
        }
        $contents = file_get_contents($filename);
        if (!$contents || !json_is_valid($contents)) {
            return [];
        }
        $value = json_decode($contents, true);
        return is_array($value) ? $value : [];
    }

    private static function normalizePublicUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }
        $path = '/' . ltrim($path, '/');
        return str_starts_with($path, '/public/') ? substr($path, strlen('/public')) : $path;
    }

    private function resolvePublicPath(string $url): string
    {
        return Paths::join($this->runtimeRoot ?? $this->workingDirectory, 'public', ltrim($url, '/'));
    }

    /** @param array<string, mixed> $overrides */
    private static function validateOverrides(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            $valid = match ($key) {
                'enabled' => is_bool($value),
                'bundleUrl' => is_string($value) && trim($value) !== '',
                'hotReload' => is_array($value),
                default => false,
            };
            if (!$valid) {
                throw new InvalidArgumentException("Invalid application webComponents.$key configuration.");
            }
        }
        foreach ($overrides['hotReload'] ?? [] as $key => $value) {
            $valid = match ($key) {
                'enabled' => is_bool($value),
                'path' => is_string($value) && trim($value) !== '',
                'pollInterval' => is_int($value) && $value > 0,
                default => false,
            };
            if (!$valid) {
                throw new InvalidArgumentException("Invalid application webComponents.hotReload.$key configuration.");
            }
        }
    }
}
