<?php

namespace Assegai\Core\Rendering;

/**
 *
 */
class ViewMeta
{
  const DEFAULT_PROPS = [
    'name' => 'width=device-width, initial-scale=1.0'
  ];
  /**
   *
   */
  public function __construct(
    public readonly array $httpEquiv = [],
    public readonly array $props = [],
  )
  {
  }

  /**
   * @return string
   */
  public function __toString(): string
  {
    $html = $this->generateCharsetTag();
    $html .= $this->generateHttpEquivTags();
    $html .= $this->generateAttributeTags();

    return $html;
  }

  /**
   * * @return static
   * @param array<string, mixed> $meta
   */
  public static function createFromArray(array $meta): self
  {
    return new self(httpEquiv: $meta['httpEquiv'] ?? [], props: $meta['props'] ?? []);
  }

  /**
   * @deprecated Use createFromArray() instead. Scheduled for removal in Assegai Core 0.13.0.
   * @param array<string, mixed> $meta
   */
  public static function fromArray(array $meta): self
  {
    return static::createFromArray($meta);
  }

  /**
   * @return string
   */
  private function generateCharsetTag(): string
  {
    return "<meta charset='UTF-8' />" . PHP_EOL;
  }

  /**
   * @return string
   */
  private function generateHttpEquivTags(): string
  {
    $html = '';
    foreach ($this->httpEquiv as $name => $content)
    {
      $escapedName = htmlspecialchars((string)$name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $escapedContent = htmlspecialchars((string)$content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $html .= "<meta http-equiv='$escapedName' content='$escapedContent' />" . PHP_EOL;
    }
    return $html;
  }

  /**
   * @return string
   */
  private function generateAttributeTags(): string
  {    $html = '';
    foreach ($this->props as $name => $content)
    {
      $escapedName = htmlspecialchars((string)$name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $escapedContent = htmlspecialchars((string)$content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $html .= "<meta name='$escapedName' content='$escapedContent'>" . PHP_EOL;
    }
    return $html;
  }
}
