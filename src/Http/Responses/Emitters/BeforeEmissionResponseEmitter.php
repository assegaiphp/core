<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Responses\Emitters;

use Assegai\Core\Http\Responses\FileByteRange;
use Assegai\Core\Http\Responses\FileResponseStream;
use Assegai\Core\Http\Responses\Interfaces\FileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\RangedFileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Http\Responses\Interfaces\StreamFileResponseEmitterInterface;
use Closure;
use LogicException;

/** Runs request cleanup after rendering and before the runtime sends a response. */
class BeforeEmissionResponseEmitter implements ResponseEmitterInterface
{
  protected function __construct(
    private readonly ResponseEmitterInterface $emitter,
    protected readonly Closure $beforeEmission,
  ) {
  }

  public static function wrap(ResponseEmitterInterface $emitter, Closure $beforeEmission): ResponseEmitterInterface
  {
    if ($emitter instanceof FileResponseEmitterInterface) {
      return new class($emitter, $beforeEmission) extends BeforeEmissionResponseEmitter implements StreamFileResponseEmitterInterface {
        public function __construct(
          private readonly FileResponseEmitterInterface $fileEmitter,
          Closure $beforeEmission,
        ) {
          parent::__construct($fileEmitter, $beforeEmission);
        }

        public function emitFile(string $filename, ?ResponseInterface $response = null): void
        {
          ($this->beforeEmission)();
          $this->fileEmitter->emitFile($filename, $response);
        }

        public function supportsFileRanges(): bool
        {
          return $this->fileEmitter instanceof RangedFileResponseEmitterInterface &&
            $this->fileEmitter->supportsFileRanges();
        }

        public function emitFileRange(string $filename, FileByteRange $range, ?ResponseInterface $response = null): void
        {
          if (!$this->fileEmitter instanceof RangedFileResponseEmitterInterface) {
            throw new LogicException('The wrapped file emitter does not support byte ranges.');
          }
          ($this->beforeEmission)();
          $this->fileEmitter->emitFileRange($filename, $range, $response);
        }

        public function supportsFileStreams(): bool
        {
          return $this->fileEmitter instanceof StreamFileResponseEmitterInterface && $this->fileEmitter->supportsFileStreams();
        }

        public function emitFileStream(FileResponseStream $file, FileByteRange $range, ?ResponseInterface $response = null): void
        {
          if (!$this->fileEmitter instanceof StreamFileResponseEmitterInterface) {
            throw new LogicException('The wrapped file emitter does not accept opened files.');
          }
          ($this->beforeEmission)();
          $this->fileEmitter->emitFileStream($file, $range, $response);
        }
      };
    }

    return new self($emitter, $beforeEmission);
  }

  public function emit(string $body, ?ResponseInterface $response = null): void
  {
    ($this->beforeEmission)();
    $this->emitter->emit($body, $response);
  }
}
