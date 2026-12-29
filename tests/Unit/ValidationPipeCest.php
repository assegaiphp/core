<?php

namespace Unit;

use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Pipes\ValidationPipe;
use Tests\Mocks\InvalidMockDto;
use Tests\Mocks\ValidMockDto;
use Tests\Support\UnitTester;

class ValidationPipeCest
{
  public function _after(): void
  {
    Response::resolveCurrent()->reset();
    http_response_code(200);
  }

  public function checkTheTransformMethod(UnitTester $I): void
  {
    $pipe = new ValidationPipe();
    $I->assertSame(1, $pipe->transform(1));
    $validMockDto = new ValidMockDto();
    $I->assertSame($validMockDto, $pipe->transform($validMockDto));

    try {
      $pipe->transform(new InvalidMockDto());
      $I->fail('An invalid DTO reached the handler.');
    } catch (BadRequestException $exception) {
      $I->assertSame(400, $exception->getStatus()->code);
      $body = json_decode($exception->getResponse(), true, flags: JSON_THROW_ON_ERROR);
      $I->assertSame(400, $body['statusCode']);
      $I->assertSame('Invalid request data.', $body['message']);
    }
  }
}
