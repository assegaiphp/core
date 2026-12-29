<?php

namespace Assegai\Core\Attributes\Http;

use Assegai\Core\Attributes\Injectable;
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
 * Binds the current request body to the target parameter.
 *
 * @package Assegai\Core\Attributes\Http
 */
#[Injectable]
#[Attribute(Attribute::TARGET_PARAMETER)]
class Body
{
  /**
   * @var string|array<string, mixed>|stdClass|null $value
   */
  public string|array|stdClass|null $value;

  /**
   * Body constructor.
   *
   * @param string|null $key The key of the body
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
    $this->value = (new RequestParameterBinder(Injector::getInstance()))->bindInput(
      null, Request::resolveCurrent()->getBody(), $key, $pipes,
    );
  }
}
