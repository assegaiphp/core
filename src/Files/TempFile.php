<?php

namespace Assegai\Core\Files;

use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Util\Paths;
use JetBrains\PhpStorm\ArrayShape;

/**
 *
 */
#[Injectable]
class TempFile
{
  /**
   * @var string
   */
  protected string $targetDirectory;
  /**
   * @var string
   */
  protected string $targetFilename;

  /**
   * @param string|null $name
   * @param string|null $fullPath
   * @param string|null $type
   * @param string|null $tmpName
   * @param int|null $error
   * @param int|null $size
   * @param string|null $extension
   */
  public function __construct(
    public ?string $name = null,
    public ?string $fullPath = null,
    public ?string $type = null,
    public ?string $tmpName = null,
    public ?int $error = 0,
    public ?int $size = 0,
    protected ?string $extension = null
  )
  {
    $this->targetDirectory = Paths::getUploadDirectory();
    $this->targetFilename = $this->targetDirectory . "/$this->name";
    if (! $this->extension)
    {
      $this->extension = strtolower(pathinfo($this->targetFilename, PATHINFO_EXTENSION));
    }
  }

  /**
   * @return string
   */
  public function getTargetFilename(): string
  {
    return $this->targetFilename;
  }

  /**
   * @param string $targetFilename
   */
  public function setTargetFilename(string $targetFilename): void
  {
    $this->targetFilename = $targetFilename;
  }

  /**
   * @return array
   */
  #[ArrayShape(['name' => "string", 'fullPath' => "string", 'type' => "null|string", 'tmpName' => "string", 'error' => "int", 'size' => "int"])]
  public function toArray(): array
  {
    return [
      'name' => $this->name,
      'fullPath' => $this->fullPath,
      'type' => $this->type,
      'tmpName' => $this->tmpName,
      'error' => $this->error,
      'size' => $this->size,
    ];
  }

  /**
   * * @return static
   * @param array<string, mixed> $array
   */
  public static function createFromArray(array $array): self
  {
    return new self(
      name: $array['name'] ?? '',
      fullPath: $array['fullPath'] ?? '',
      type: $array['type'] ?? '',
      tmpName: $array['tmpName'] ?? '',
      error: $array['error'] ?? 0,
      size: $array['size'] ?? 0,
    );
  }

  /**
   * @deprecated Use createFromArray() instead. Scheduled for removal in Assegai Core 0.13.0.
   * @param array<string, mixed> $array
   */
  public static function fromArray(array $array): self
  {
    return static::createFromArray($array);
  }

  /**
   * @return string
   */
  public function toJSON(): string
  {
    return json_encode($this->toArray());
  }

  /**
   * @return string
   */
  public function __toString(): string
  {
    return $this->toJSON();
  }
}
