<?php

namespace Assegai\Core\Http\Cors;

use Assegai\Core\Http\Requests\Interfaces\RequestInterface;
use Assegai\Core\Http\Responses\FileByteRange;
use Assegai\Core\Http\Responses\FileResponseStream;
use Assegai\Core\Http\Responses\Interfaces\FileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\RangedFileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Http\Responses\Interfaces\StreamFileResponseEmitterInterface;
use LogicException;

/**
 * Applies CORS immediately before delegating file emission to the active runtime.
 */
final readonly class CorsFileResponseEmitter implements StreamFileResponseEmitterInterface
{
  public function __construct(
    private FileResponseEmitterInterface $emitter,
    private RequestInterface $request,
    private CorsProcessor $processor,
  )
  {
  }

  public function emit(string $body, ?ResponseInterface $response = null): void
  {
    $this->applyCors($response);
    $this->emitter->emit($body, $response);
  }

  public function emitFile(string $filename, ?ResponseInterface $response = null): void
  {
    $this->applyCors($response);
    $this->emitter->emitFile($filename, $response);
  }

  public function supportsFileRanges(): bool
  {
    return $this->emitter instanceof RangedFileResponseEmitterInterface && $this->emitter->supportsFileRanges();
  }

  public function emitFileRange(string $filename, FileByteRange $range, ?ResponseInterface $response = null): void
  {
    if (!$this->emitter instanceof RangedFileResponseEmitterInterface) {
      throw new LogicException('The wrapped file emitter does not support byte ranges.');
    }
    $this->applyCors($response);
    $this->emitter->emitFileRange($filename, $range, $response);
  }

  public function supportsFileStreams(): bool
  {
    return $this->emitter instanceof StreamFileResponseEmitterInterface && $this->emitter->supportsFileStreams();
  }

  public function emitFileStream(FileResponseStream $file, FileByteRange $range, ?ResponseInterface $response = null): void
  {
    if (!$this->emitter instanceof StreamFileResponseEmitterInterface) {
      throw new LogicException('The wrapped file emitter does not accept opened files.');
    }
    $this->applyCors($response);
    $this->emitter->emitFileStream($file, $range, $response);
  }

  private function applyCors(?ResponseInterface $response): void
  {
    if ($response) {
      $this->processor->apply($this->request, $response);
    }
  }
}
