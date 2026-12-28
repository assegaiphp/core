<?php

namespace Assegai\Core\Exceptions\Http;

use Assegai\Core\Http\HttpStatus;
use Assegai\Core\Http\HttpStatusCode;
use Assegai\Core\Http\Responses\Responders\Responder;
use Exception;
use stdClass;
use Throwable;

/**
 * Class HttpException
 */
class HttpException extends Exception
{
  /** @var string|stdClass|array<string, mixed> */
  protected readonly string|stdClass|array $response;
  protected HttpStatusCode $status;

  /**
   * @param string|stdClass|array<string, mixed> $message
   */
  public function __construct(string|stdClass|array $message = '', ?HttpStatusCode $status = null, ?Throwable $previous = null)
  {
    $this->response = $message;

    $this->setStatus($status);
    parent::__construct(is_string($message) ? $message : (json_encode($message) ?: ''), previous: $previous);
  }

  public final function __toString(): string
  {
    return $this->getResponse();
  }

  public final function getResponse(): string
  {
    return json_encode((!is_string($this->response)) ? $this->response : ['statusCode' => $this->status->code, 'message' => $this->response !== '' ? $this->response : $this->status->name, 'error' => $this->status->name]) ?: '';
  }

  public final function getStatus(): HttpStatusCode
  {
    return $this->status;
  }

  protected final function setStatus(?HttpStatusCode $status): void
  {
    $this->status = $status ?? HttpStatus::createInternalServerError();

    Responder::resolveCurrent()->setResponseCode($this->status);
  }
}
