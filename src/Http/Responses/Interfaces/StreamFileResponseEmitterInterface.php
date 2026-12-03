<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Responses\Interfaces;

use Assegai\Core\Http\Responses\FileByteRange;
use Assegai\Core\Http\Responses\FileResponseStream;

/** Optional capability for emitting bytes from an already opened file. */
interface StreamFileResponseEmitterInterface extends RangedFileResponseEmitterInterface
{
  public function supportsFileStreams(): bool;

  public function emitFileStream(
    FileResponseStream $file,
    FileByteRange $range,
    ?ResponseInterface $response = null,
  ): void;
}
