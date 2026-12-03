<?php

namespace Assegai\Core\Http\Responses\Emitters;

use Assegai\Core\Http\Responses\Exceptions\CommittedFileResponseException;
use Assegai\Core\Http\Responses\FileByteRange;
use Assegai\Core\Http\Responses\FileResponseStream;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Http\Responses\Interfaces\StreamFileResponseEmitterInterface;
use LogicException;
use RuntimeException;

class OpenSwooleResponseEmitter implements StreamFileResponseEmitterInterface
{
  public function __construct(
    private readonly object $target,
  )
  {
  }

  /**
   * @inheritDoc
   */
  public function emit(string $body, ?ResponseInterface $response = null): void
  {
    if (!$this->prepareResponse($response)) {
      return;
    }

    if (method_exists($this->target, 'end')) {
      $this->target->end($body);
    }
  }

  public function emitFile(string $filename, ?ResponseInterface $response = null): void
  {
    $this->emitOpenedFile($filename, $response);
  }

  public function supportsFileRanges(): bool
  {
    return $this->supportsFileStreams() || method_exists($this->target, 'sendfile');
  }

  public function emitFileRange(string $filename, FileByteRange $range, ?ResponseInterface $response = null): void
  {
    $this->emitOpenedFile($filename, $response, $range);
  }

  public function supportsFileStreams(): bool
  {
    return method_exists($this->target, 'write')
      && method_exists($this->target, 'end')
      && method_exists($this->target, 'close');
  }

  public function emitFileStream(FileResponseStream $file, FileByteRange $range, ?ResponseInterface $response = null): void
  {
    $target = $this->target;
    if (!method_exists($target, 'write') || !method_exists($target, 'end') || !method_exists($target, 'close')) {
      throw new LogicException('The active OpenSwoole response does not accept opened files.');
    }
    $chunks = $file->readChunks($range);
    $chunks->current();
    // OpenSwoole frames writes using chunked transfer encoding.
    $response?->removeHeader('Content-Length');
    if (!$this->prepareResponse($response)) {
      return;
    }

    try {
      foreach ($chunks as $chunk) {
        if ($target->write($chunk) === false) {
          throw new RuntimeException('OpenSwoole failed to write the response file.');
        }
      }
      if ($target->end() === false) {
        throw new RuntimeException('OpenSwoole failed to finish the response file.');
      }
    } catch (RuntimeException $error) {
      $target->close();
      throw new CommittedFileResponseException('Unable to finish streaming the response file.', previous: $error);
    }
  }

  private function emitOpenedFile(string $filename, ?ResponseInterface $response, ?FileByteRange $range = null): void
  {
    if (!$this->supportsFileStreams()) {
      $this->sendFile($filename, $response, $range);
      return;
    }

    $file = FileResponseStream::open($filename);
    try {
      if ($range === null && $file->size === 0) {
        $this->emit('', $response);
      } else {
        $this->emitFileStream($file, $range ?? new FileByteRange(0, $file->size), $response);
      }
    } finally {
      $file->close();
    }
  }

  private function sendFile(string $filename, ?ResponseInterface $response, ?FileByteRange $range = null): void
  {
    if (method_exists($this->target, 'isWritable') && !$this->target->isWritable()) {
      return;
    }

    if (!method_exists($this->target, 'sendfile')) {
      throw new RuntimeException('The active OpenSwoole response does not support file streaming.');
    }

    if (!$this->prepareResponse($response)) {
      return;
    }

    $sent = $range === null
      ? $this->target->sendfile($filename)
      : $this->target->sendfile($filename, $range->offset, $range->length);
    if ($sent === false) {
      throw new RuntimeException('OpenSwoole failed to stream the response file.');
    }
  }

  private function prepareResponse(?ResponseInterface $response): bool
  {
    if (method_exists($this->target, 'isWritable') && !$this->target->isWritable()) {
      return false;
    }

    if (!$response) {
      return true;
    }

    if (method_exists($this->target, 'status')) {
      $this->target->status($response->getStatusCode());
    }

    foreach ($response->getHeaders() as $header) {
      if (method_exists($this->target, 'header')) {
        $this->target->header($header['name'], $header['value']);
      }
    }

    return true;
  }
}
