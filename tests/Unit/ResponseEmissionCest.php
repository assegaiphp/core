<?php

namespace Tests\Unit;

use Assegai\Core\Http\Responses\Emitters\BeforeEmissionResponseEmitter;
use Assegai\Core\Http\Responses\Emitters\OpenSwooleResponseEmitter;
use Assegai\Core\Http\Responses\Emitters\PhpResponseEmitter;
use Assegai\Core\Http\Responses\Exceptions\CommittedFileResponseException;
use Assegai\Core\Http\Responses\FileByteRange;
use Assegai\Core\Http\Responses\FileResponseStream;
use Assegai\Core\Http\Responses\Interfaces\RangedFileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Http\Responses\Interfaces\StreamFileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Responders\JsonResponder;
use Assegai\Core\Http\Responses\Responders\Responder;
use Assegai\Core\Http\Responses\Response;
use ReflectionException;
use ReflectionProperty;
use Tests\Support\UnitTester;

class ResponseEmissionCest
{
  public function _before(): void
  {
    header_remove();
    http_response_code(200);
    Response::setInstance(Response::create());
    $this->resetSingleton(Responder::class);
  }

  public function _after(): void
  {
    header_remove();
    http_response_code(200);
    Response::setInstance(null);
    $this->resetSingleton(Responder::class);
  }

  public function testPhpResponseEmitterDoesNotTerminateExecution(UnitTester $I): void
  {
    $response = Response::create();
    $response->setPlainTextBody('Hello world');
    $response->setStatus(202);
    $emitter = new PhpResponseEmitter();
    $continued = false;

    ob_start();
    $emitter->emit('Hello world', $response);
    $continued = true;
    $output = ob_get_clean();

    $I->assertSame('Hello world', $output);
    $I->assertTrue($continued);
    $I->assertSame(202, http_response_code());
  }

  public function testPhpResponseEmitterStreamsFileBodies(UnitTester $I): void
  {
    $filename = tempnam(sys_get_temp_dir(), 'assegai-response-');

    if (!is_string($filename)) {
      throw new \RuntimeException('Unable to create a temporary response file.');
    }

    file_put_contents($filename, 'streamed-file-body');

    $response = Response::create();
    $response->setStatus(200);
    $response->setHeader('Content-Type', 'application/octet-stream');
    $emitter = new PhpResponseEmitter();

    ob_start();

    try {
      $emitter->emitFile($filename, $response);
      $output = ob_get_clean();
    } finally {
      if (ob_get_level() > 0) {
        ob_end_clean();
      }

      if (is_file($filename)) {
        unlink($filename);
      }
    }

    $I->assertSame('streamed-file-body', $output);
  }

  public function testJsonResponderReturnsAfterRawEmission(UnitTester $I): void
  {
    $response = Response::create();
    $response->setRawJsonBody([
      'openapi' => '3.1.0',
      'info' => ['title' => 'Test API'],
    ]);

    $emitter = $this->createCapturingEmitter();
    $responder = new JsonResponder($emitter);

    $responder->respond($response);

    $I->assertCount(1, $emitter->emissions);
    $I->assertSame('3.1.0', json_decode($emitter->emissions[0]['body'], true)['openapi']);
  }

  public function testLegacyBodyMethodsKeepTheSameResponse(UnitTester $I): void
  {
    $cases = [
      ['json', 'setJsonBody', ['data' => true]],
      ['jsonRaw', 'setRawJsonBody', ['data' => true]],
      ['html', 'setHtmlBody', '<p>Hello</p>'],
      ['plainText', 'setPlainTextBody', '<p>Hello</p>'],
    ];

    foreach ($cases as [$oldMethod, $newMethod, $body]) {
      $old = Response::create();
      $new = Response::create();
      $I->assertSame($old, $old->{$oldMethod}($body));
      $I->assertSame($new, $new->{$newMethod}($body));
      $I->assertSame($new->getBody(), $old->getBody());
      $I->assertSame($new->getContentType(), $old->getContentType());
      $I->assertSame($new->shouldWrapJsonBody(), $old->shouldWrapJsonBody());
    }
  }

  public function testPhpResponseEmitterWritesOnlyTheRequestedBytes(UnitTester $I): void
  {
    $filename = tempnam(sys_get_temp_dir(), 'assegai-range-');
    if ($filename === false) {
      throw new \RuntimeException('Unable to create a temporary response file.');
    }
    $contents = str_repeat('0123456789abcdef', 5000);
    file_put_contents($filename, $contents);
    $level = ob_get_level();
    $cleanupCalls = 0;
    ob_start();
    try {
      $emitter = BeforeEmissionResponseEmitter::wrap(new PhpResponseEmitter(), static function () use (&$cleanupCalls): void {
        if (ob_get_length() !== 0) {
          throw new \LogicException('Response bytes reached the client before cleanup.');
        }
        ++$cleanupCalls;
      });
      $I->assertInstanceOf(RangedFileResponseEmitterInterface::class, $emitter);
      $I->assertTrue($emitter->supportsFileRanges());
      $emitter->emitFileRange($filename, new FileByteRange(7, 70001));
      $I->assertSame(substr($contents, 7, 70001), ob_get_contents());
      $I->assertSame(1, $cleanupCalls);
    } finally {
      if (ob_get_level() > $level) {
        ob_end_clean();
      }
      unlink($filename);
    }
  }

  public function testRedirectResponsesEmitOnceWithoutFallingThrough(UnitTester $I): void
  {
    $response = Response::create();
    $response->redirect('/next', 302);
    $emitter = $this->createCapturingEmitter();
    $responder = Responder::getInstance();
    $responder->setEmitter($emitter);

    $responder->respond($response);

    $I->assertCount(1, $emitter->emissions);
    $I->assertStringContainsString('Redirecting to', $emitter->emissions[0]['body']);
    $I->assertSame('/next', $emitter->emissions[0]['response']?->getRedirectUrl());
  }

  public function testOpenedResponseRetainsItsBytesAfterThePublicPathIsReplaced(UnitTester $I): void
  {
    if (PHP_OS_FAMILY === 'Windows') {
      $I->markTestSkipped('Replacing a path with an open file handle is a POSIX fixture.');
    }

    $filename = tempnam(sys_get_temp_dir(), 'assegai-range-');
    if ($filename === false) {
      throw new \RuntimeException('Unable to create a temporary response file.');
    }
    file_put_contents($filename, '0123456789');
    file_put_contents($filename . '.new', 'replacement');
    $file = FileResponseStream::open($filename);
    $emitter = BeforeEmissionResponseEmitter::wrap(new PhpResponseEmitter(), static function () use ($filename): void {
      rename($filename . '.new', $filename);
    });

    ob_start();
    try {
      $I->assertSame(10, $file->size);
      $I->assertInstanceOf(StreamFileResponseEmitterInterface::class, $emitter);
      $I->assertTrue($emitter->supportsFileStreams());
      $emitter->emitFileStream($file, new FileByteRange(5, 4));
      $I->assertSame('5678', ob_get_contents());
      $I->assertSame('replacement', file_get_contents($filename));
    } finally {
      ob_end_clean();
      $file->close();
      unlink($filename);
      if (is_file($filename . '.new')) {
        unlink($filename . '.new');
      }
    }
  }

  public function testInterruptedOpenSwooleStreamClosesWithoutASecondResponse(UnitTester $I): void
  {
    $filename = tempnam(sys_get_temp_dir(), 'assegai-range-');
    if ($filename === false) {
      throw new \RuntimeException('Unable to create a temporary response file.');
    }
    file_put_contents($filename, str_repeat('a', 131072));
    $file = FileResponseStream::open($filename);
    $target = new class($filename) {
      public int $bytes = 0;
      public bool $ended = false;
      public bool $closed = false;

      public function __construct(private readonly string $filename) {}

      public function write(string $chunk): bool
      {
        $this->bytes += strlen($chunk);
        file_put_contents($this->filename, '');
        return true;
      }

      public function end(): bool
      {
        $this->ended = true;
        return true;
      }

      public function close(): bool
      {
        $this->closed = true;
        return true;
      }
    };

    try {
      $emitter = new OpenSwooleResponseEmitter($target);
      $I->assertTrue($emitter->supportsFileStreams());
      $I->expectThrowable(CommittedFileResponseException::class, fn () =>
        $emitter->emitFileStream($file, new FileByteRange(0, $file->size))
      );
      $I->assertSame(65536, $target->bytes);
      $I->assertTrue($target->closed);
      $I->assertFalse($target->ended);
    } finally {
      $file->close();
      unlink($filename);
    }
  }

  /**
   * @return object{emissions: array<int, array{body: string, response: ResponseInterface|null}>}&ResponseEmitterInterface
   */
  private function createCapturingEmitter(): object
  {
    return new class implements ResponseEmitterInterface {
      /** @var array<int, array{body: string, response: ResponseInterface|null}> */
      public array $emissions = [];

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        $this->emissions[] = [
          'body' => $body,
          'response' => $response,
        ];
      }
    };
  }

  /**
   * @param class-string $className
   * @throws ReflectionException
   */
  private function resetSingleton(string $className): void
  {
    $instanceProperty = new ReflectionProperty($className, 'instance');
    $instanceProperty->setValue(null, null);
  }
}
