<?php

namespace Assegai\Core\Attributes\Http;

use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Exceptions\Container\EntryNotFoundException;
use Assegai\Core\Exceptions\RenderingException;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Interfaces\IPipeTransform;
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
    $request = Request::resolveCurrent();
    $value = $request->getBody();

    if ($this->pipes) {
      if(is_string($this->pipes)) {
        if (!is_subclass_of($this->pipes, IPipeTransform::class, true)) {
          throw new EntryNotFoundException($this->pipes);
        }

        /** @var IPipeTransform $pipe */
        $pipe = new $this->pipes;
        $value = $pipe->transform($value);
      } else if (is_array($this->pipes)) {
        foreach ($this->pipes as $pipe) {
          if ($pipe instanceof IPipeTransform) {
            $value = $pipe->transform($value);
          }
        }
      } else {
        $value = $this->pipes->transform($value);
      }
    }

    $this->value = $value;

    if (!empty($this->key) && isset($this->value->{$this->key})) {
      $this->value = $this->value->{$this->key};
    }
  }
}
