<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Responses\Enumerations;

/** @internal */
enum FileRangeOutcome
{
  case Ignored;
  case Unsatisfiable;
}
