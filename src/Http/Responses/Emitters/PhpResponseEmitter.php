<?php

namespace Assegai\Core\Http\Responses\Emitters;

use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Http\Responses\FileByteRange;
use Assegai\Core\Http\Responses\Interfaces\RangedFileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use RuntimeException;

class PhpResponseEmitter implements RangedFileResponseEmitterInterface
{
  /**
   * @inheritDoc
   * @throws HttpException
   */
  public function emit(string $body, ?ResponseInterface $response = null): void
  {
    $this->emitMetadata($response);

    echo $body;
  }

  public function emitFile(string $filename, ?ResponseInterface $response = null): void
  {
    $this->emitFileStream($filename, $response);
  }

  public function supportsFileRanges(): bool
  {
    return true;
  }

  public function emitFileRange(string $filename, FileByteRange $range, ?ResponseInterface $response = null): void
  {
    $this->emitFileStream($filename, $response, $range);
  }

  private function emitFileStream(string $filename, ?ResponseInterface $response, ?FileByteRange $range = null): void
  {
    $stream = @fopen($filename, 'rb');

    if ($stream === false) {
      throw new RuntimeException('Unable to open the response file for streaming.');
    }

    try {
      if ($range !== null && fseek($stream, $range->offset) !== 0) {
        throw new RuntimeException('Unable to seek to the start of the response file range.');
      }
      $this->emitMetadata($response);
      if ($range === null) {
        fpassthru($stream);
        return;
      }

      $remaining = $range->length;
      while ($remaining > 0) {
        $chunk = fread($stream, min($remaining, 65536));
        if ($chunk === false || $chunk === '') {
          throw new RuntimeException('The response file ended before the requested range.');
        }
        echo $chunk;
        $remaining -= strlen($chunk);
      }
    } finally {
      fclose($stream);
    }
  }

  /**
   * @throws HttpException
   */
  private function emitMetadata(?ResponseInterface $response): void
  {
    if (!$response) {
      return;
    }

    if (false === http_response_code($response->getStatusCode())) {
      throw new HttpException("Failed to set HTTP status code to {$response->getStatusCode()}");
    }

    $response->sendHeaders();
  }
}
