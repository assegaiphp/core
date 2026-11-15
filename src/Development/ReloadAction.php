<?php

declare(strict_types=1);

namespace Assegai\Core\Development;

enum ReloadAction
{
  case Publish;
  case Heartbeat;
  case Deactivate;
}
