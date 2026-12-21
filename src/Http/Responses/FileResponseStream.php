<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Responses;

use Generator;
use RuntimeException;

/** An opened public file and the size observed on that same handle. */
final readonly class FileResponseStream
{
  private const int CHUNK_SIZE = 65536;

  /** @param resource $stream */
  private function __construct(private mixed $stream, public int $size)
  {
  }

  public static function open(string $path): self
  {
    $stream = @fopen($path, 'rb');
    if ($stream === false) {
      throw new RuntimeException('Unable to open the response file for streaming.');
    }

    $stat = fstat($stream);
    if ($stat === false || $stat['size'] < 0 || ($stat['mode'] & 0170000) !== 0100000) {
      fclose($stream);
      throw new RuntimeException('Unable to read the response file metadata.');
    }

    return new self($stream, $stat['size']);
  }

  public function readPrefix(): string
  {
    $prefix = stream_get_contents($this->stream, self::CHUNK_SIZE, 0);
    if ($prefix === false) {
      throw new RuntimeException('Unable to read the response file type.');
    }
    return $prefix;
  }

  /** @return Generator<int, string> */
  public function readChunks(FileByteRange $range): Generator
  {
    if ($range->getLastByte() >= $this->size || fseek($this->stream, $range->offset) !== 0) {
      throw new RuntimeException('The response file cannot satisfy the selected range.');
    }

    $remaining = $range->length;
    while ($remaining > 0) {
      $chunk = fread($this->stream, min($remaining, self::CHUNK_SIZE));
      if ($chunk === false || $chunk === '') {
        throw new RuntimeException('The response file ended before the selected bytes were read.');
      }
      $remaining -= strlen($chunk);
      yield $chunk;
    }
  }

  public function close(): void
  {
    fclose($this->stream);
  }
}
