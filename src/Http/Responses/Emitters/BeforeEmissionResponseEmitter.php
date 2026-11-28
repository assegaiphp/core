<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Responses\Emitters;

use Assegai\Core\Http\Responses\Interfaces\FileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Closure;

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
      return new class($emitter, $beforeEmission) extends BeforeEmissionResponseEmitter implements FileResponseEmitterInterface {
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
