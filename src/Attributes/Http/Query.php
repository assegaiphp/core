<?php

namespace Assegai\Core\Attributes\Http;

use Assegai\Core\Http\Requests\RequestQuery;
use Assegai\Core\Http\Requests\Request;
use Attribute;

/**
 * Binds the current client request `Query` object to the target parameter.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class Query
{
  /**
   * @var array<string, mixed>|string|RequestQuery
   */
  public array|string|RequestQuery $value;

  /**
   * @param string|null $key
   */
  public function __construct(public readonly ?string $key = null)
  {
    $request = Request::resolveCurrent();
    $this->value = $request->getQuery();

    if ($this->key !== null && $this->key !== '') {
      $this->value = $this->value->get($this->key);
    }
  }
}
