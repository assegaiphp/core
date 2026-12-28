<?php

namespace Assegai\Core\Pipes;

use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Interfaces\IPipeTransform;
use Assegai\Core\Util\TypeManager;
use stdClass;

class ParseIntPipe implements IPipeTransform
{

  /**
   * @param mixed $value
   * @param array|stdClass|null $metaData
   * @return int
   */
  public function transform(mixed $value, array|stdClass|null $metaData = null): int
  {
    if (!TypeManager::canParseInteger($value))
    {
      throw new BadRequestException('Expected a number in the integer range.');
    }

    return intval($value);
  }
}
