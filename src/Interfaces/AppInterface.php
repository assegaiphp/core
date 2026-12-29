<?php

namespace Assegai\Core\Interfaces;

use Assegai\Core\Exceptions\Interfaces\ExceptionFilterInterface;
use Assegai\Core\Http\Cors\CorsOptions;
use Exception;
use Psr\Log\LoggerInterface;
use Throwable;

interface AppInterface
{
  /**
   * Sets the app configuration to the given config properties.
   *
   * @param mixed|null $config The configuration properties.
   * @return self
   */
  public function configure(mixed $config = null): self;

  /**
   * Enables application-level Cross-Origin Resource Sharing.
   *
   * @param CorsOptions|array<string, mixed>|callable|null $options
   * @return static
   */
  public function enableCors(CorsOptions|array|callable|null $options = null): static;

  /**
   * Appends transformations and validators for bound request values.
   *
   * @param IPipeTransform|array<array-key, IPipeTransform|class-string<IPipeTransform>> $pipes
   * @return static The current `App` instance.
   */
  public function useGlobalPipes(IPipeTransform|array $pipes): self;

  /**
   * Specifies a list of interceptors that should be used by the `App` instance.
   *
   * @param IAssegaiInterceptor|string|array $interceptors A list of interceptors to be used by the `App` instance.
   * @return static The current `App` instance.
   */
  public function useGlobalInterceptors(IAssegaiInterceptor|string|array $interceptors): self;

  /**
   * @param ExceptionFilterInterface|class-string<ExceptionFilterInterface>|array<class-string<ExceptionFilterInterface>|ExceptionFilterInterface> $filters
   * @param class-string<Throwable>|array<class-string<Throwable>> $type
   * @return self
   */
  public function useGlobalFilters(ExceptionFilterInterface|string|array $filters, string|array $type = Exception::class): self;

  /**
   * Sets a logger instance that should be user by the `App` instance.
   *
   * @param LoggerInterface $logger The logger instance to be used by the `App` instance.
   * @return self
   */
  public function setLogger(LoggerInterface $logger): self;

  /**
   * Runs the current application.
   *
   * @return void
   */
  public function run(): void;
}
