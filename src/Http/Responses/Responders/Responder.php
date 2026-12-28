<?php

namespace Assegai\Core\Http\Responses\Responders;

use Assegai\Core\Http\HttpStatus;
use Assegai\Core\Http\HttpStatusCode;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Requests\Interfaces\RequestInterface;
use Assegai\Core\Http\Responses\Emitters\PhpResponseEmitter;
use Assegai\Core\Http\Responses\Enumerations\ResponderType;
use Assegai\Core\Http\Responses\Interfaces\ResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponderInterface;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Injector;
use Assegai\Core\Rendering\Engines\DefaultTemplateEngine;
use Assegai\Core\Rendering\Engines\ViewEngine;
use Assegai\Core\Rendering\Interfaces\TemplateEngineInterface;
use Assegai\Core\Runtimes\RuntimeContext;

/**
 * Contains useful methods for managing the Response object.
 */
class Responder implements ResponderInterface
{
  /**
   * @var Responder|null The Responder instance.
   */
  private static ?Responder $instance = null;
  /**
   * @var ViewEngine The ViewEngine instance.
   */
  private ViewEngine $viewEngine;
  /**
   * @var TemplateEngineInterface The TemplateEngine instance.
   */
  private TemplateEngineInterface $templateEngine;
  /**
   * @var ResponderInterface The context.
   */
  protected ResponderInterface $context;
  /**
   * @var ResponderType The ResponderType.
   */
  protected ResponderType $responderType;
  /**
   * @var ResponseEmitterInterface The active response emitter.
   */
  protected ResponseEmitterInterface $emitter;

  /**
   * Constructs a Responder.
   */
  private final function __construct()
  {
    $this->viewEngine = ViewEngine::getInstance();
    $this->templateEngine = new DefaultTemplateEngine();
    $this->emitter = new PhpResponseEmitter();
    $this->context = ResponderFactory::createResponder(data: [
      'templateEngine' => $this->templateEngine,
      'emitter' => $this->emitter,
    ]);
  }

  /**
   * Creates a fresh responder instance for an application context.
   *
   * @return Responder
   */
  public static function create(): Responder
  {
    return new Responder();
  }

  /**
   * Get an instance of Responder.
   *
   * @return Responder The Responder instance.
   */
  public static function getInstance(): Responder
  {
    if (!self::$instance) {
      self::$instance = new Responder();
    }

    return self::$instance;
  }

  /**
   * Returns the responder bound to the active application context when available.
   *
   * @return Responder
   */
  public static function resolveCurrent(): Responder
  {
    $responder = RuntimeContext::get(self::class);

    if ($responder instanceof self) {
      return $responder;
    }

    $responder = RuntimeContext::get(ResponderInterface::class);

    if ($responder instanceof self) {
      return $responder;
    }

    $injector = Injector::getInstance();
    $responder = $injector->get(self::class);

    if ($responder instanceof self) {
      return $responder;
    }

    return self::getInstance();
  }

  /** @deprecated Use resolveCurrent() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function current(): Responder
  {
    return self::resolveCurrent();
  }

  /**
   * Set the TemplateEngine instance.
   *
   * @param TemplateEngineInterface $templateEngine The TemplateEngine instance.
   * @return void
   */
  public function setTemplateEngine(TemplateEngineInterface $templateEngine): void
  {
    $this->templateEngine = $templateEngine;
  }

  /**
   * Get the TemplateEngine instance.
   *
   * @return TemplateEngineInterface The TemplateEngine instance.
   */
  public function getTemplateEngine(): TemplateEngineInterface
  {
    return $this->templateEngine;
  }

  /**
   * Sets the response emitter used by downstream responders.
   *
   * @param ResponseEmitterInterface $emitter
   * @return void
   */
  public function setEmitter(ResponseEmitterInterface $emitter): void
  {
    $this->emitter = $emitter;
  }

  /**
   * Returns the active response emitter.
   *
   * @return ResponseEmitterInterface
   */
  public function getEmitter(): ResponseEmitterInterface
  {
    return $this->emitter;
  }

  /**
   * Get Request instance
   *
   * @return Request The Request instance.
   */
  public function getRequest(): RequestInterface
  {
    return Request::resolveCurrent();
  }

  /**
   * @inheritDoc
   */
  public function respond(mixed $response, HttpStatusCode|int|null $code = null): void
  {
    if ($response instanceof ResponseInterface) {
      if ($code) {
        $response->setStatus($code);
      }

      $this->setResponseCode($response->getStatus());

      if ($response->isRedirect()) {
        $redirectUrl = htmlspecialchars($response->getRedirectUrl() ?? '/', ENT_QUOTES | ENT_HTML5);
        $this->emitter->emit(<<<HTML
<!DOCTYPE html>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <title>Redirecting...</title>
  </head>
  <body>
    Redirecting to <a href="{$redirectUrl}">{$redirectUrl}</a>.
  </body>
</html>
HTML, $response);
        return;
      }
    } elseif ($code) {
      $this->setResponseCode($code);
    }

    $this->context =
      ResponderFactory::createResponder(
        ResponderType::resolveFromResponse($response),
        [
          'viewEngine' => $this->viewEngine,
          'templateEngine' => $this->templateEngine,
          'emitter' => $this->emitter,
          'request' => $this->getRequest(),
          'response' => Response::resolveCurrent(),
          'responder' => $this,
        ]
      );

    $this->context->respond($response, $code);
  }

  /**
   * Set the response code.
   *
   * @param HttpStatusCode|int|null $code The code to set.
   * @return void
   */
  public function setResponseCode(HttpStatusCode|int|null $code = 200): void
  {
    if (!$code) {
      return;
    }

    $codeObject = is_int($code) ? HttpStatus::createFromCode($code) : $code;
    Response::resolveCurrent()->setStatus($codeObject);
  }
}
