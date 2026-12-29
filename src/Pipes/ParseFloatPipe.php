<?php

namespace Assegai\Core\Pipes;

use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Interfaces\IPipeTransform;
use Assegai\Core\Util\TypeManager;
use stdClass;

class ParseFloatPipe implements IPipeTransform
{

  /**
   * @param mixed $value
   * @param array|stdClass|null $metaData
   * @return float
   */
  public function transform(mixed $value, array|stdClass|null $metaData = null): float
  {
    if (!TypeManager::canParseFloat($value))
    {
      throw new BadRequestException('Expected a finite number.');
    }

    return floatval($value);
  }
}
