<?php

namespace Assegai\Core\Attributes;

use Assegai\Core\Exceptions\RenderingException;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\IPipeTransform;
use Assegai\Core\Routing\RequestParameterBinder;
use Attribute;
use ReflectionException;
use stdClass;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

/**
 * An attribute that binds a function parameter to a request parameter. If no key is specified, then the whole request
 * parameter object will be bound.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class Param
{
  public readonly string|stdClass $value;

  /**
   * @param string|null $key
   * @param array<int, IPipeTransform|string>|IPipeTransform|string|null $pipes
   * @throws RenderingException
   * @throws ReflectionException
   * @throws LoaderError
   * @throws RuntimeError
   * @throws SyntaxError
   */
  public function __construct(
    public readonly ?string $key = null,
    public readonly array|IPipeTransform|string|null $pipes = null
  )
  {
    $value = (new RequestParameterBinder(Injector::getInstance()))->bindInput(
      null, (object)Request::resolveCurrent()->getParams(), $key, $pipes,
    );

    $this->value = match(true) {
      $value instanceof stdClass => $value,
      is_array($value) => (object)$value,
      is_bool($value),
      is_numeric($value) => (string)$value,
      is_string($value) => $value,
      default => new stdClass()
    };
  }
}
