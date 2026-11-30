<?php

namespace Assegai\Core\Http\Responses\Emitters;

use Assegai\Core\Http\Responses\FileByteRange;
use Assegai\Core\Http\Responses\Interfaces\RangedFileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use RuntimeException;

class OpenSwooleResponseEmitter implements RangedFileResponseEmitterInterface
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
    $this->sendFile($filename, $response);
  }

  public function supportsFileRanges(): bool
  {
    return method_exists($this->target, 'sendfile');
  }

  public function emitFileRange(string $filename, FileByteRange $range, ?ResponseInterface $response = null): void
  {
    $this->sendFile($filename, $response, $range);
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
