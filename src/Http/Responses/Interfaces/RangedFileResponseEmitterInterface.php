<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Responses\Interfaces;

use Assegai\Core\Http\Responses\FileByteRange;

/** Optional capability for runtimes that can stream an exact slice of a file. */
interface RangedFileResponseEmitterInterface extends FileResponseEmitterInterface
{
  public function supportsFileRanges(): bool;

  public function emitFileRange(
    string $filename,
    FileByteRange $range,
    ?ResponseInterface $response = null,
  ): void;
}
