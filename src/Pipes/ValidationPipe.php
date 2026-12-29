<?php

namespace Assegai\Core\Pipes;

use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Interfaces\BoundValuePipeInterface;
use Assegai\Validation\Validator;
use ReflectionException;
use stdClass;

/**
 * Provides a convenient approach to enforce validation rules for all incoming client payloads, where the specific
 * rules are declared with simple annotations in local class/DTO declarations in each module.
 */
class ValidationPipe implements BoundValuePipeInterface
{

  /**
   * @inheritDoc
   * @throws ReflectionException|BadRequestException
   */
  public function transform(mixed $value, array|stdClass|null $metaData = null): mixed
  {
    if (!is_object($value))
    {
      return $value;
    }

    if (!Validator::validateClass($value))
    {
      throw new BadRequestException('Invalid request data.');
    }

    return $value;
  }
}
