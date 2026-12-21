<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Responses;

use Assegai\Core\Http\Responses\Enumerations\FileRangeOutcome;
use InvalidArgumentException;

final readonly class FileByteRange
{
  public function __construct(public int $offset, public int $length)
  {
    if ($offset < 0 || $length < 1 || $length > PHP_INT_MAX - $offset) {
      throw new InvalidArgumentException('A file range needs a nonnegative offset and a bounded positive length.');
    }
  }

  public function getLastByte(): int
  {
    return $this->offset + $this->length - 1;
  }

  /** @deprecated Use getLastByte() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public function lastByte(): int
  {
    return $this->getLastByte();
  }

  /** @internal */
  public static function resolve(string $header, int $size): self|FileRangeOutcome
  {
    if (strlen($header) > 1024 ||
        preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/i', trim($header, " \t"), $parts) !== 1 ||
        ($parts[1] === '' && $parts[2] === '')) {
      return FileRangeOutcome::Ignored;
    }

    $first = ltrim($parts[1], '0');
    $last = ltrim($parts[2], '0');
    if ($parts[1] === '') {
      $length = min((int)$last, $size);
      return $length === 0 ? FileRangeOutcome::Unsatisfiable : new self($size - $length, $length);
    }

    if ($parts[2] !== '' &&
        (strlen($first) > strlen($last) || (strlen($first) === strlen($last) && strcmp($first, $last) > 0))) {
      return FileRangeOutcome::Ignored;
    }

    // Positive decimal strings beyond PHP_INT_MAX saturate when cast to int.
    $offset = (int)$first;
    if ($offset >= $size) {
      return FileRangeOutcome::Unsatisfiable;
    }

    $end = $parts[2] === '' ? $size - 1 : min((int)$last, $size - 1);
    return new self($offset, $end - $offset + 1);
  }
}
