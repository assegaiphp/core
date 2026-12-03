<?php

declare(strict_types=1);

namespace Assegai\Core\Http\Responses\Exceptions;

use RuntimeException;

/** The response already started and must not be replaced by an error body. */
final class CommittedFileResponseException extends RuntimeException
{
}
