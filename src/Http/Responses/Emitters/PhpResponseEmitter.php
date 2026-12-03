<?php

namespace Assegai\Core\Http\Responses\Emitters;

use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Http\Responses\Exceptions\CommittedFileResponseException;
use Assegai\Core\Http\Responses\FileByteRange;
use Assegai\Core\Http\Responses\FileResponseStream;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Http\Responses\Interfaces\StreamFileResponseEmitterInterface;
use RuntimeException;

class PhpResponseEmitter implements StreamFileResponseEmitterInterface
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
    $this->emitOpenedFile($filename, $response);
  }

  public function supportsFileRanges(): bool
  {
    return true;
  }

  public function emitFileRange(string $filename, FileByteRange $range, ?ResponseInterface $response = null): void
  {
    $this->emitOpenedFile($filename, $response, $range);
  }

  public function supportsFileStreams(): bool
  {
    return true;
  }

  public function emitFileStream(FileResponseStream $file, FileByteRange $range, ?ResponseInterface $response = null): void
  {
    $chunks = $file->readChunks($range);
    $chunks->current();
    $this->emitMetadata($response);

    try {
      foreach ($chunks as $chunk) {
        echo $chunk;
      }
    } catch (RuntimeException $error) {
      throw new CommittedFileResponseException('Unable to finish streaming the response file.', previous: $error);
    }
  }

  private function emitOpenedFile(string $filename, ?ResponseInterface $response, ?FileByteRange $range = null): void
  {
    $file = FileResponseStream::open($filename);
    try {
      if ($range === null && $file->size === 0) {
        $this->emitMetadata($response);
      } else {
        $this->emitFileStream($file, $range ?? new FileByteRange(0, $file->size), $response);
      }
    } finally {
      $file->close();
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
