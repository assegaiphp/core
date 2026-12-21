<?php

namespace Assegai\Core\Exceptions\Handlers;

use Assegai\Core\Config;
use Assegai\Core\Enumerations\EnvironmentType;
use Assegai\Core\Enumerations\Http\RequestMethod;
use Assegai\Core\Enumerations\Http\ContentType;
use Assegai\Core\Exceptions\Handlers\Concerns\EmitsErrorResponses;
use Assegai\Core\Exceptions\Handlers\Concerns\LogsHandledExceptions;
use Assegai\Core\Exceptions\Handlers\Support\FrameworkErrorPageRenderer;
use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Exceptions\Interfaces\ErrorHandlerInterface;
use Assegai\Core\Http\HttpStatus;
use ErrorException;
use Psr\Log\LoggerInterface;
use Throwable;
use Whoops\Handler\JsonResponseHandler;
use Whoops\Handler\PlainTextHandler;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

/**
 * The Whoops error handler for the Assegai framework.
 *
 * @package Assegai\Core\Exceptions\Handlers
 */
class WhoopsErrorHandler implements ErrorHandlerInterface
{
    use EmitsErrorResponses;
    use LogsHandledExceptions;

    /**
     * WhoopsExceptionHandler constructor.
     */
    public function __construct(protected LoggerInterface $logger)
    {
    }

    /**
     * @inheritDoc
     */
    public function handle(int $errno, string $errstr, string $errfile, int $errline): void
    {
        $this->handleError(new ErrorException($errstr, 0, $errno, $errfile, $errline));
    }

    /**
     * @inheritDoc
     */
    public function handleError(Throwable $error): void
    {
        $this->logHandledException($error);

        $whoops = $this->createWhoopsRun();

        ob_start();
        $renderedBody = $whoops->handleException($error);
        $bufferedBody = ob_get_clean() ?: '';
        $body = is_string($renderedBody) && $renderedBody !== '' ? $renderedBody : $bufferedBody;

        if ($body === '') {
            $body = $this->buildFallbackBody($error);
        }

        $this->emitErrorResponse(
            body: $body,
            contentType: $this->getResponseContentType(),
            statusCode: $error instanceof HttpException ? $error->getStatus()->code : 500,
        );
    }

    /**
     * Builds a fresh Whoops runner for the current request context.
     *
     * @return Run
     */
    protected function createWhoopsRun(): Run
    {
        $whoops = new Run();
        $whoops->allowQuit(false);
        $handler = match ($this->getResponseMode()) {
            'plain' => new PlainTextHandler(),
            'json' => new JsonResponseHandler(),
            default => new PrettyPageHandler(),
        };
        $whoops->pushHandler($handler);

        return $whoops;
    }

    /**
     * @return 'html'|'json'|'plain'
     */
    protected function getResponseMode(): string
    {
        if ($this->isCliContext()) {
            return 'plain';
        }

        return $this->isHtmlRequest() ? 'html' : 'json';
    }

    protected function getContentType(): string
    {
        return match ($this->getResponseMode()) {
            'plain' => 'text/plain',
            'json' => 'application/json',
            default => 'text/html',
        };
    }

    protected function getResponseContentType(): ContentType
    {
        return match ($this->getResponseMode()) {
            'plain' => ContentType::PLAIN,
            'json' => ContentType::JSON,
            default => ContentType::HTML,
        };
    }

    protected function isCliContext(): bool
    {
        return PHP_SAPI === 'cli' && !$this->hasActiveHttpRequestContext();
    }

    protected function isHtmlRequest(): bool
    {
        if ($this->hasActiveHttpRequestContext()) {
            return $this->resolveActiveRequest()->getMethod() === RequestMethod::GET;
        }

        return ($_SERVER['REQUEST_METHOD'] ?? '') === RequestMethod::GET->value;
    }

    protected function buildFallbackBody(Throwable $error): string
    {
        $status = HttpStatus::createFromCode($error instanceof HttpException ? $error->getStatus()->code : 500);

        return match ($this->getResponseMode()) {
            'plain' => Config::getEnvironment() === EnvironmentType::PRODUCTION
                ? $status->name
                : ($error->getMessage() !== '' ? $error->getMessage() : $status->name),
            'json' => (json_encode(match (Config::getEnvironment()) {
                EnvironmentType::PRODUCTION => [
                    'statusCode' => $status->code,
                    'message' => $status->name,
                ],
                default => [
                    'statusCode' => $status->code,
                    'message' => $error->getMessage() !== '' ? $error->getMessage() : $status->name,
                    'error' => $status->name,
                ],
            }) ?: '{}'),
            default => FrameworkErrorPageRenderer::render(
                statusCode: $status->code,
                statusName: $status->name,
                heading: 'Internal server error',
                message: match (Config::getEnvironment()) {
                    EnvironmentType::PRODUCTION => 'The framework hit an internal error while processing this request.',
                    default => $error->getMessage() !== '' ? $error->getMessage() : 'A PHP runtime error occurred.',
                },
                details: Config::getEnvironment() === EnvironmentType::PRODUCTION
                    ? null
                    : basename($error->getFile()) . ':' . $error->getLine(),
            ),
        };
    }
}
