<?php

namespace Assegai\Core\Rendering;

use Assegai\Core\Config as FrameworkConfig;
use Assegai\Core\Config\AppConfig;
use Assegai\Core\Enumerations\ViewType;
use Assegai\Core\Runtimes\RuntimeContext;

/**
 * Shared document-level properties for rendered HTML responses.
 *
 * This class is intentionally rendering-agnostic, so it can be used by both
 * view responses and component responses.
 */
class DocumentProperties
{
    /**
     * The default view type.
     */
    const ViewType DEFAULT_TYPE = ViewType::HTML;

    /**
     * The default document title.
     */
    const string DEFAULT_TITLE = 'AssegaiPHP';

    /**
     * The default inline styles.
     */
    const array DEFAULT_STYLES = [];

    /**
     * The default linked stylesheets.
     */
    const array DEFAULT_LINKS = ['/css/style.css'];

    /**
     * The default inline head scripts.
     */
    const array DEFAULT_HEAD_SCRIPTS = [];

    /**
     * The default inline body scripts.
     */
    const array DEFAULT_BODY_SCRIPTS = [];

    /**
     * The default external head scripts.
     */
    const array DEFAULT_HEAD_SCRIPT_URLS = ['/js/main.js'];

    /**
     * The default external body scripts.
     */
    const array DEFAULT_BODY_SCRIPT_URLS = [];

    /**
     * The default base URL.
     */
    const string DEFAULT_BASE = '/';

    /**
     * The default document language.
     */
    const string DEFAULT_LANG = 'en';

    /**
     * The default favicon.
     */
    const array DEFAULT_FAVICON = ['/favicon.ico', 'image/x-icon'];

    /**
     * Tag indentation.
     */
    private const string PADDING = '  ';
    private const string HTMX_VERSION = '2.0.8';
    private const string DEFAULT_HTMX_LINK = 'https://unpkg.com/htmx.org@';

    /**
     * @var ViewMeta
     */
    public readonly ViewMeta $meta;

    /**
     * @param ViewType $type
     * @param string $title
     * @param array<int, string> $styles
     * @param ViewMeta|array<string, mixed> $meta
     * @param array<int, string|array<int|string, bool|int|float|string|null>> $links
     * @param array<int, string> $headScripts
     * @param array<int, string> $bodyScripts
     * @param array<int, string|array<string, bool|int|float|string|null>> $headScriptUrls
     * @param array<int, string|array<string, bool|int|float|string|null>> $bodyScriptUrls
     * @param string $base
     * @param string $lang The site's language
     * @param array<int, string> $favicon The link to the site's favicon
     * @param string $htmxLink The link to the HTMX library
     */
    public function __construct(
        public readonly ViewType $type = self::DEFAULT_TYPE,
        public readonly string   $title = self::DEFAULT_TITLE,
        public readonly array    $styles = self::DEFAULT_STYLES,
        ViewMeta|array           $meta = new ViewMeta(),
        public readonly array    $links = self::DEFAULT_LINKS,
        public readonly array    $headScripts = self::DEFAULT_HEAD_SCRIPTS,
        public readonly array    $bodyScripts = self::DEFAULT_BODY_SCRIPTS,
        public readonly array    $headScriptUrls = self::DEFAULT_HEAD_SCRIPT_URLS,
        public readonly array    $bodyScriptUrls = self::DEFAULT_BODY_SCRIPT_URLS,
        public readonly ?string   $base = self::DEFAULT_BASE,
        public readonly string   $lang = self::DEFAULT_LANG,
        public readonly array    $favicon = self::DEFAULT_FAVICON,
        public readonly string   $htmxLink = self::DEFAULT_HTMX_LINK . self::HTMX_VERSION,
  )
  {
      $this->meta = is_array($meta) ? ViewMeta::createFromArray($meta) : $meta;
  }

    /**
     * Builds document properties from per-render props merged onto the global
     * `app` document config in `config/default.php`.
     *
     * @param array<string, mixed> $props
     */
    public static function createFromArray(array $props): static
    {
        $documentConfig = static::getDocumentConfig();

        return new static(
            type: array_key_exists('type', $props) ? $props['type'] : ($documentConfig['type'] ?? static::DEFAULT_TYPE),
            title: array_key_exists('title', $props) ? (string)$props['title'] : (string)($documentConfig['title'] ?? static::DEFAULT_TITLE),
            styles: static::mergeLists(static::resolveConfigList($documentConfig, 'styles', static::DEFAULT_STYLES), $props, 'styles'),
            meta: static::resolveMeta($documentConfig, $props),
            links: static::mergeLists(static::resolveConfigList($documentConfig, 'links', static::DEFAULT_LINKS), $props, 'links'),
            headScripts: static::mergeLists(static::resolveConfigList($documentConfig, 'headScripts', static::DEFAULT_HEAD_SCRIPTS), $props, 'headScripts'),
            bodyScripts: static::mergeLists(static::resolveConfigList($documentConfig, 'bodyScripts', static::DEFAULT_BODY_SCRIPTS), $props, 'bodyScripts'),
            headScriptUrls: static::mergeLists(static::resolveConfigList($documentConfig, 'headScriptUrls', static::DEFAULT_HEAD_SCRIPT_URLS), $props, 'headScriptUrls'),
            bodyScriptUrls: static::mergeLists(static::resolveConfigList($documentConfig, 'bodyScriptUrls', static::DEFAULT_BODY_SCRIPT_URLS), $props, 'bodyScriptUrls'),
            base: array_key_exists('base', $props) ? (string)$props['base'] : (string)($documentConfig['base'] ?? static::DEFAULT_BASE),
            lang: array_key_exists('lang', $props) ? (string)$props['lang'] : (string)($documentConfig['lang'] ?? static::DEFAULT_LANG),
            favicon: static::resolveFavicon($documentConfig, $props),
            htmxLink: static::resolveHtmxLink($documentConfig, $props),
        );
    }

    /**
     * @deprecated Use createFromArray() instead. Scheduled for removal in Assegai Core 0.13.0.
     * @param array<string, mixed> $props
     */
    public static function fromArray(array $props): static
    {
        return static::createFromArray($props);
    }

    /**
     * @param array<string, mixed> $documentConfig
     * @param array<string, mixed> $props
     */
    protected static function resolveHtmxLink(array $documentConfig, array $props): string
    {
        if (array_key_exists('htmxLink', $props)) {
            return (string)$props['htmxLink'];
        }

        if (array_key_exists('htmxLink', $documentConfig)) {
            return (string)$documentConfig['htmxLink'];
        }

        return self::DEFAULT_HTMX_LINK . self::HTMX_VERSION;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getDocumentConfig(): array
    {
        $appConfig = RuntimeContext::get(AppConfig::class);
        $config = $appConfig instanceof AppConfig ? $appConfig->get('app') : FrameworkConfig::get('app');

        return is_array($config) ? $config : [];
    }

    /**
     * @param array<int, mixed> $base
     * @param array<string, mixed> $props
     * @return array<int, mixed>
     */
    protected static function mergeLists(array $base, array $props, string $key): array
    {
        if (!array_key_exists($key, $props) || !is_array($props[$key])) {
            return $base;
        }

        return array_values([...$base, ...$props[$key]]);
    }

    /**
     * @param array<string, mixed> $documentConfig
     * @param array<int, mixed> $default
     * @return array<int, mixed>
     */
    protected static function resolveConfigList(array $documentConfig, string $key, array $default): array
    {
        return is_array($documentConfig[$key] ?? null)
            ? $documentConfig[$key]
            : $default;
    }

    /**
     * @param array<string, mixed> $documentConfig
     * @param array<string, mixed> $props
     * @return array<string, mixed>|ViewMeta
     */
    protected static function resolveMeta(array $documentConfig, array $props): array|ViewMeta
    {
        $configMeta = is_array($documentConfig['meta'] ?? null)
            ? $documentConfig['meta']
            : [];

        if (!array_key_exists('meta', $props)) {
            return $configMeta !== [] ? $configMeta : new ViewMeta();
        }

        if (!is_array($props['meta'])) {
            return $configMeta !== [] ? $configMeta : new ViewMeta();
        }

        return array_replace_recursive($configMeta, $props['meta']);
    }

    /**
     * @param array<string, mixed> $documentConfig
     * @param array<string, mixed> $props
     * @return array<int, string>
     */
    protected static function resolveFavicon(array $documentConfig, array $props): array
    {
        if (array_key_exists('favicon', $props) && is_array($props['favicon'])) {
            return $props['favicon'];
        }

        if (is_array($documentConfig['favicon'] ?? null)) {
            return $documentConfig['favicon'];
        }

        return static::DEFAULT_FAVICON;
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->generateMetaTags()
            . $this->generateTitleTag()
            . $this->generateHeadAssetTags();
    }

    /**
     * @return string
     */
    private function generateMetaTags(): string
    {
        return (string)$this->meta;
    }

    /**
     * @return string
     */
    private function generateTitleTag(): string
    {
        $title = htmlspecialchars(
            $this->title ?: static::DEFAULT_TITLE,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );

        return $this->getIndent(2) . "<title>$title</title>" . PHP_EOL;
    }

    /**
     * @param int $level
     * @return string
     */
    private function getIndent(int $level = 1): string
    {
        return str_repeat(self::PADDING, $level);
    }

    /**
     * Renders non-meta head tags such as links, scripts, and favicon tags.
     */
    public function generateHeadAssetTags(): string
    {
        return $this->generateFaviconLinkTag()
            . $this->generateStyleTag()
            . $this->generateLinkTags()
            . $this->generateHeadScriptTags()
            . $this->generateHeadScriptImportTags()
            . $this->generateBaseTag();
    }

    /**
     * @return string
     */
    private function generateFaviconLinkTag(): string
    {
        [$href, $type] = $this->favicon;

        if (!$href) {
            $href = static::DEFAULT_FAVICON[0];
        }

        if (!$type) {
            $type = static::DEFAULT_FAVICON[1];
        }

        $attributes = $this->renderHtmlAttributes([
            'rel' => 'shortcut icon',
            'href' => (string)$href,
            'type' => (string)$type,
        ]);

        return $this->getIndent(2) . "<link$attributes />" . PHP_EOL;
    }

    /**
     * @return string
     */
    private function generateStyleTag(): string
    {
        $html = '';

        if ($this->styles === []) {
            return $html;
        }

        $html .= $this->getIndent(2) . "<style>" . PHP_EOL;

        foreach ($this->styles as $style) {
            $html .= $this->getIndent(3) . $style . PHP_EOL;
        }

        $html .= $this->getIndent(2) . "</style>" . PHP_EOL;

        return $html;
    }

    /**
     * @return string
     */
    private function generateLinkTags(): string
    {
        $html = '';

        foreach ($this->links as $link) {
            $attributes = $this->normalizeLinkAttributes($link);

            if ($attributes === null) {
                continue;
            }

            $renderedAttributes = $this->renderHtmlAttributes($attributes);

            if ($renderedAttributes === '') {
                continue;
            }

            $html .= $this->getIndent(2) . "<link$renderedAttributes />" . PHP_EOL;
        }

        return $html;
    }

    /**
     * @return string
     */
    private function generateHeadScriptTags(): string
    {
        $html = '';

        if ($this->headScripts === []) {
            return $html;
        }

        $html .= $this->getIndent(2) . "<script>";

        foreach ($this->headScripts as $code) {
            $html .= $this->getIndent(3) . $code . PHP_EOL;
        }

        $html .= $this->getIndent(2) . "</script>" . PHP_EOL;

        return $html;
    }

    /**
     * @return string
     */
    private function generateHeadScriptImportTags(): string
    {
        $html = '';

        foreach ($this->headScriptUrls as $scriptDefinition) {
            $html .= $this->renderExternalScriptTag($scriptDefinition, 2, true);
        }

        return $html;
    }

    /**
     * @return string
     */
    private function generateBaseTag(): string
    {
        if (!$this->base) {
            return '';
        }

        $attributes = $this->renderHtmlAttributes(['href' => $this->base]);

        return $this->getIndent(2) . "<base$attributes />" . PHP_EOL;
    }

    /**
     * @return string
     */
    public function generateBodyScriptTags(): string
    {
        $html = '';

        if ($this->bodyScripts === []) {
            return $html;
        }

        $html .= "<script>";

        foreach ($this->bodyScripts as $code) {
            $html .= $code . PHP_EOL;
        }

        $html .= "</script>";

        return $html;
    }

    /**
     * @return string
     */
    public function generateBodyScriptImportTags(): string
    {
        $html = '';

        foreach ($this->bodyScriptUrls as $scriptDefinition) {
            $html .= $this->renderExternalScriptTag($scriptDefinition);
        }

        return $html;
    }

    /**
     * @param mixed $scriptDefinition
     * @param int $indentLevel
     * @param bool $deferFirst
     * @return string
     */
    private function renderExternalScriptTag(mixed $scriptDefinition, int $indentLevel = 0, bool $deferFirst = false): string
    {
        $attributes = $this->normalizeScriptAttributes($scriptDefinition);

        if ($attributes === null) {
            return '';
        }

        if (!array_key_exists('defer', $attributes) && !array_key_exists('async', $attributes)) {
            if ($deferFirst) {
                $attributes = ['defer' => true, ...$attributes];
            } else {
                $attributes['defer'] = true;
            }
        }

        $renderedAttributes = $this->renderHtmlAttributes($attributes);

        if ($renderedAttributes === '') {
            return '';
        }

        $indent = $indentLevel > 0 ? $this->getIndent($indentLevel) : '';
        $lineEnding = $indentLevel > 0 ? PHP_EOL : '';

        return $indent . "<script$renderedAttributes></script>" . $lineEnding;
    }

    /**
     * @param mixed $linkDefinition
     * @return array<string, bool|int|float|string|null>|null
     */
    private function normalizeLinkAttributes(mixed $linkDefinition): ?array
    {
        if (is_string($linkDefinition)) {
            $href = trim($linkDefinition);

            return $href === '' ? null : ['rel' => 'stylesheet', 'href' => $href];
        }

        if (!is_array($linkDefinition)) {
            return null;
        }

        if (array_is_list($linkDefinition)) {
            [$rel, $href] = match (count($linkDefinition)) {
                0 => ['', ''],
                1 => ['', $linkDefinition[0]],
                default => [$linkDefinition[0], $linkDefinition[1]],
            };

            $attributes = [
                'rel' => $rel,
                'href' => $href,
            ];
        } else {
            $attributes = [];

            foreach ($linkDefinition as $name => $value) {
                if (!is_string($name)) {
                    continue;
                }

                $attributes[$name] = $value;
            }
        }

        if (!array_key_exists('href', $attributes)) {
            return null;
        }

        $href = trim((string)$attributes['href']);

        if ($href === '') {
            return null;
        }

        $attributes['href'] = $href;

        if (!array_key_exists('rel', $attributes) || trim((string)$attributes['rel']) === '') {
            $attributes['rel'] = 'stylesheet';
        }

        return $attributes;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function renderHtmlAttributes(array $attributes): string
    {
        $renderedAttributes = '';

        foreach ($attributes as $name => $value) {
            $attributeName = $this->sanitizeAttributeName($name);

            if ($attributeName === null || $value === null || $value === false) {
                continue;
            }

            if (!is_bool($value) && !is_int($value) && !is_float($value) && !is_string($value)) {
                continue;
            }

            if ($value === true) {
                $renderedAttributes .= ' ' . $attributeName;
                continue;
            }

            $escapedValue = htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $renderedAttributes .= " $attributeName='$escapedValue'";
        }

        return trim($renderedAttributes) === '' ? '' : $renderedAttributes;
    }

    /**
     * @param mixed $scriptDefinition
     * @return array<string, bool|int|float|string|null>|null
     */
    private function normalizeScriptAttributes(mixed $scriptDefinition): ?array
    {
        if (is_string($scriptDefinition)) {
            $src = trim($scriptDefinition);

            return $src === '' ? null : ['src' => $src];
        }

        if (!is_array($scriptDefinition)) {
            return null;
        }

        $attributes = [];

        foreach ($scriptDefinition as $name => $value) {
            if (!is_string($name)) {
                continue;
            }

            $attributes[$name] = $value;
        }

        if (!array_key_exists('src', $attributes)) {
            return null;
        }

        $src = trim((string)$attributes['src']);

        if ($src === '') {
            return null;
        }

        $attributes['src'] = $src;

        return $attributes;
    }

    private function sanitizeAttributeName(mixed $name): ?string
    {
        if (!is_string($name)) {
            return null;
        }

        $trimmed = trim($name);

        if ($trimmed === '' || !preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:\.-]*$/', $trimmed)) {
            return null;
        }

        return $trimmed;
    }
}
