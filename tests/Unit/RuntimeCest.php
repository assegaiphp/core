<?php

namespace Tests\Runtime;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\HostParam;
use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Query;
use Assegai\Core\Attributes\Param;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\Http\Post;
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\Consumers\MiddlewareConsumer;
use Assegai\Core\Enumerations\Scope;
use Assegai\Core\Http\Requests\Interfaces\RequestInterface;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Interfaces\AssegaiModuleInterface;
use Assegai\Core\Interfaces\OnApplicationBootstrapInterface;
use Assegai\Core\Interfaces\OnApplicationShutdownInterface;
use Assegai\Core\Interfaces\OnModuleInitInterface;
use Assegai\Core\Rendering\View;

#[Module]
class DummyAppModule implements AssegaiModuleInterface
{
  public function configure(MiddlewareConsumer $consumer): void
  {
  }
}

#[Controller('runtime-probe')]
class RuntimeProbeController
{
  #[Get]
  public function index(RequestInterface $request): Response
  {
    return Response::resolveCurrent()->setRawJsonBody([
      'path' => $request->getPath(),
      'limit' => $request->getLimit(),
      'lang' => $request->getLang(),
      'cookie' => $request->getCookies('mode'),
      'remote_ip' => $request->getRemoteIp(),
      'connection_address' => Request::resolveCurrent()->getConnectionAddress(),
    ]);
  }

  #[Get('session/write')]
  public function writeSession(): Response
  {
    $_SESSION['principal'] = 'alice';

    return Response::resolveCurrent()->setRawJsonBody(['stored' => 'alice']);
  }

  #[Get('session/read')]
  public function readSession(): Response
  {
    return Response::resolveCurrent()->setRawJsonBody(['principal' => $_SESSION['principal'] ?? null]);
  }

  #[Get('session/view')]
  public function renderSession(): View
  {
    return new View('session-probe');
  }

  #[Post('json')]
  public function inspectJson(RequestInterface $request): Response
  {
    return Response::resolveCurrent()->setRawJsonBody([
      'body' => $request->getBody(),
      'session_active' => session_status() === PHP_SESSION_ACTIVE,
    ]);
  }

  #[Post('ignore-json')]
  public function ignoreJson(): Response
  {
    return Response::resolveCurrent()->setRawJsonBody(['ok' => true]);
  }

  #[Get('session/regenerate')]
  public function regenerateSession(): Response
  {
    $previousSessionId = session_id();
    session_regenerate_id(true);

    return Response::resolveCurrent()->setRawJsonBody([
      'previous' => $previousSessionId,
      'current' => session_id(),
    ]);
  }
}

#[Controller(path: 'pipe-probe', host: ':tenant.example.com')]
class PipeProbeController
{
  #[Post(':id/:slug')]
  public function inspect(
    #[HostParam('tenant')] string $host,
    #[Param('id')] string $item,
    string $slug,
    #[Query('search')] string $term,
    #[Body('label')] string $name,
    RequestInterface $request,
  ): Response {
    return Response::resolveCurrent()->setRawJsonBody([$host, $item, $slug, $term, $name, $request->getPath()]);
  }
}

#[Module(controllers: [RuntimeProbeController::class, PipeProbeController::class])]
class RuntimeAwareAppModule implements AssegaiModuleInterface
{
  public function configure(MiddlewareConsumer $consumer): void
  {
  }
}

#[Controller('worker-error-probe')]
class WorkerErrorProbeController
{
  #[Get('ok')]
  public function ok(RequestInterface $request): Response
  {
    return Response::resolveCurrent()->setRawJsonBody([
      'path' => $request->getPath(),
      'limit' => $request->getLimit(),
      'cookie' => $request->getCookies('mode'),
    ]);
  }

  #[Get('fail')]
  public function fail(): Response
  {
    throw new \RuntimeException('Worker probe failure');
  }
}

#[Module(controllers: [WorkerErrorProbeController::class])]
class WorkerErrorProbeAppModule implements AssegaiModuleInterface
{
  public function configure(MiddlewareConsumer $consumer): void
  {
  }
}

#[Controller('lifecycle-probe')]
final class LifecycleProbeController
{
  #[Get]
  public function index(): Response
  {
    return Response::resolveCurrent()->setRawJsonBody(['ok' => true]);
  }
}

final class LifecycleCounters
{
  public static int $moduleInitCalls = 0;
  public static int $applicationBootstrapCalls = 0;
  public static int $applicationShutdownCalls = 0;
  public static int $requestScopedBootstrapCalls = 0;

  public static function reset(): void
  {
    self::$moduleInitCalls = 0;
    self::$applicationBootstrapCalls = 0;
    self::$applicationShutdownCalls = 0;
    self::$requestScopedBootstrapCalls = 0;
  }
}

#[Injectable]
final class LifecycleAwareProvider implements OnModuleInitInterface, OnApplicationBootstrapInterface, OnApplicationShutdownInterface
{
  public function onModuleInit(): void
  {
    LifecycleCounters::$moduleInitCalls++;
  }

  public function onApplicationBootstrap(): void
  {
    LifecycleCounters::$applicationBootstrapCalls++;
  }

  public function onApplicationShutdown(): void
  {
    LifecycleCounters::$applicationShutdownCalls++;
  }
}

#[Injectable(options: ['scope' => Scope::REQUEST, 'durable' => false])]
final class RequestScopedLifecycleProvider implements OnApplicationBootstrapInterface
{
  public function onApplicationBootstrap(): void
  {
    LifecycleCounters::$requestScopedBootstrapCalls++;
  }
}

#[Module(
  controllers: [LifecycleProbeController::class],
  providers: [
    LifecycleAwareProvider::class,
    RequestScopedLifecycleProvider::class,
  ],
)]
final class LifecycleAwareAppModule implements AssegaiModuleInterface
{
  public function configure(MiddlewareConsumer $consumer): void
  {
  }
}

namespace Unit;

use Assegai\Core\App;
use Assegai\Core\ApplicationPaths;
use Assegai\Core\AssegaiFactory;
use Assegai\Core\ControllerManager;
use Assegai\Core\Http\Requests\Interfaces\RequestInterface;
use Assegai\Core\Http\Requests\RuntimeRequestContext;
use Assegai\Core\Http\Responses\Emitters\OpenSwooleResponseEmitter;
use Assegai\Core\Http\Responses\Interfaces\FileResponseEmitterInterface;
use Assegai\Core\Interfaces\AppInterface;
use Assegai\Core\Interfaces\IPipeTransform;
use Assegai\Core\Interfaces\HttpRuntimeInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Responses\Responders\Responder;
use Assegai\Core\Http\Responses\Response as HttpResponse;
use Assegai\Core\Injector;
use Assegai\Core\ModuleManager;
use Assegai\Core\Runtimes\RuntimeContext;
use Assegai\Core\Runtimes\OpenSwoole\Interfaces\OpenSwooleHttpServerInterface;
use Assegai\Core\Runtimes\OpenSwoole\Interfaces\OpenSwooleServerFactoryInterface;
use Assegai\Core\Runtimes\OpenSwooleHttpRuntime;
use Assegai\Core\Runtimes\PhpHttpRuntime;
use Assegai\Core\Routing\Router;
use InvalidArgumentException;
use ReflectionProperty;
use Tests\Runtime\RuntimeAwareAppModule;
use Tests\Runtime\WorkerErrorProbeAppModule;
use Tests\Support\UnitTester;

class RuntimeCest
{
  private string $workingDirectory = '';
  private string $originalWorkingDirectory = '';
  private string $composerFile = '';
  private string $sourceDirectory = '';
  private string $viewsDirectory = '';
  private string $configDirectory = '';
  private string $appConfigFile = '';
  private string $projectConfigFile = '';
  private bool $createdSourceDirectory = false;
  private bool $createdViewsDirectory = false;
  private bool $createdConfigDirectory = false;

  public function _before(UnitTester $I): void
  {
    $this->originalWorkingDirectory = getcwd() ?: '.';
    $this->workingDirectory = dirname(__DIR__, 2) . '/tests/Unit/src_test';
    $this->composerFile = $this->workingDirectory . '/composer.json';
    $this->sourceDirectory = $this->workingDirectory . '/src';
    $this->viewsDirectory = $this->sourceDirectory . '/Views';
    $this->configDirectory = $this->workingDirectory . '/config';
    $this->appConfigFile = $this->configDirectory . '/default.php';
    $this->projectConfigFile = $this->workingDirectory . '/assegai.json';

    if (!is_dir($this->workingDirectory)) {
      @mkdir($this->workingDirectory, 0777, true);
    }

    chdir($this->workingDirectory);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_SCHEME'] = 'http';
    $_SERVER['HTTP_HOST'] = 'localhost:5050';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['CONTENT_TYPE'] = '';
    $_GET['path'] = '';

    if (!is_dir($this->sourceDirectory)) {
      @mkdir($this->sourceDirectory, 0777, true);
      $this->createdSourceDirectory = true;
    }

    if (!is_dir($this->viewsDirectory)) {
      @mkdir($this->viewsDirectory, 0777, true);
      $this->createdViewsDirectory = true;
    }

    if (!is_file($this->composerFile)) {
      file_put_contents($this->composerFile, json_encode([
        'name' => 'tests/runtime-app',
        'version' => '0.1.0',
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    if (!is_dir($this->configDirectory)) {
      @mkdir($this->configDirectory, 0777, true);
      $this->createdConfigDirectory = true;
    }

    file_put_contents($this->appConfigFile, "<?php\n\nreturn [];\n");
    file_put_contents($this->projectConfigFile, json_encode([], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $this->resetSingleton(Injector::class);
    $this->resetSingleton(ModuleManager::class);
    $this->resetSingleton(ControllerManager::class);
    $this->resetSingleton(Router::class);
    $this->resetSingleton(Request::class);
    $this->resetSingleton(HttpResponse::class);
    $this->resetSingleton(Responder::class);
    RuntimeContext::flush();
    \Tests\Runtime\LifecycleCounters::reset();
  }

  public function _after(UnitTester $I): void
  {
    if (is_file($this->composerFile)) {
      unlink($this->composerFile);
    }

    if (is_file($this->appConfigFile)) {
      unlink($this->appConfigFile);
    }

    if (is_file($this->projectConfigFile)) {
      unlink($this->projectConfigFile);
    }

    if ($this->createdViewsDirectory && is_dir($this->viewsDirectory)) {
      rmdir($this->viewsDirectory);
    }

    if ($this->createdSourceDirectory && is_dir($this->sourceDirectory)) {
      rmdir($this->sourceDirectory);
    }

    if ($this->createdConfigDirectory && is_dir($this->configDirectory)) {
      rmdir($this->configDirectory);
    }

    $this->resetSingleton(Injector::class);
    $this->resetSingleton(ModuleManager::class);
    $this->resetSingleton(ControllerManager::class);
    $this->resetSingleton(Router::class);
    $this->resetSingleton(Request::class);
    $this->resetSingleton(HttpResponse::class);
    $this->resetSingleton(Responder::class);
    RuntimeContext::flush();
    \Tests\Runtime\LifecycleCounters::reset();

    chdir($this->originalWorkingDirectory);
  }

  public function testAssegaiFactoryUsesTheDefaultPhpRuntime(UnitTester $I): void
  {
    $app = AssegaiFactory::create('Tests\\Runtime\\DummyAppModule');

    $I->assertInstanceOf(PhpHttpRuntime::class, $app->getRuntime());
    $I->assertSame('php', $app->getRuntime()->getName());
  }

  public function testFactoryCreatesFreshManagerGraphsPerApp(UnitTester $I): void
  {
    $firstApp = AssegaiFactory::create('Tests\\Runtime\\DummyAppModule');
    $secondApp = AssegaiFactory::create('Tests\\Runtime\\DummyAppModule');

    $I->assertNotSame($this->readProtectedProperty($firstApp, 'injector'), $this->readProtectedProperty($secondApp, 'injector'));
    $I->assertNotSame($this->readProtectedProperty($firstApp, 'moduleManager'), $this->readProtectedProperty($secondApp, 'moduleManager'));
    $I->assertNotSame($this->readProtectedProperty($firstApp, 'controllerManager'), $this->readProtectedProperty($secondApp, 'controllerManager'));
    $I->assertNotSame($this->readProtectedProperty($firstApp, 'router'), $this->readProtectedProperty($secondApp, 'router'));
  }

  public function testAppRunDelegatesToTheInjectedRuntime(UnitTester $I): void
  {
    $runtime = new class implements HttpRuntimeInterface {
      public int $calls = 0;
      public ?AppInterface $app = null;

      public function getName(): string
      {
        return 'fake';
      }

      public function run(AppInterface $app, callable $handler): void
      {
        $this->calls++;
        $this->app = $app;
      }
    };

    $app = AssegaiFactory::create('Tests\\Runtime\\DummyAppModule', $runtime);
    $app->run();

    $I->assertSame(1, $runtime->calls);
    $I->assertSame($app, $runtime->app);
    $I->assertSame($runtime, $app->getRuntime());
  }

  public function testFactoryCanResolveNamedRuntimes(UnitTester $I): void
  {
    $I->assertInstanceOf(PhpHttpRuntime::class, AssegaiFactory::resolveRuntime('php'));
    $I->assertInstanceOf(OpenSwooleHttpRuntime::class, AssegaiFactory::resolveRuntime('openswoole'));
    $I->assertInstanceOf(OpenSwooleHttpRuntime::class, AssegaiFactory::resolveRuntime('swoole'));
  }

  public function testFactoryCanCreateFromProjectRuntimeConfig(UnitTester $I): void
  {
    file_put_contents($this->projectConfigFile, json_encode([
      'development' => [
        'server' => [
          'runtime' => 'openswoole',
          'host' => '127.0.0.1',
          'port' => 9512,
          'openswoole' => [
            'workerNum' => 2,
            'taskWorkerNum' => 1,
            'maxRequest' => 250,
            'enableCoroutine' => false,
            'hookFlags' => 'all',
          ],
        ],
      ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $app = AssegaiFactory::createFromProject('Tests\\Runtime\\DummyAppModule', $this->workingDirectory);

    $I->assertInstanceOf(OpenSwooleHttpRuntime::class, $app->getRuntime());
    $I->assertSame('openswoole', $app->getRuntime()->getName());
    $I->assertSame('127.0.0.1', $app->getRuntime()->getHost());
    $I->assertSame(9512, $app->getRuntime()->getPort());
    $I->assertSame(2, $app->getRuntime()->getSettings()['workerNum'] ?? null);
    $I->assertSame(1, $app->getRuntime()->getSettings()['taskWorkerNum'] ?? null);
    $I->assertSame(250, $app->getRuntime()->getSettings()['maxRequest'] ?? null);
  }

  public function testEnvironmentRuntimeOverridesTheDefaultFactoryPath(UnitTester $I): void
  {
    putenv('ASSEGAI_RUNTIME=openswoole');
    putenv('ASSEGAI_HOST=127.0.0.1');
    putenv('ASSEGAI_PORT=9513');

    try {
      $app = AssegaiFactory::create('Tests\\Runtime\\DummyAppModule');

      $I->assertInstanceOf(OpenSwooleHttpRuntime::class, $app->getRuntime());
      $I->assertSame('openswoole', $app->getRuntime()->getName());
    } finally {
      putenv('ASSEGAI_RUNTIME');
      putenv('ASSEGAI_HOST');
      putenv('ASSEGAI_PORT');
    }
  }

  public function testFactoryRejectsUnknownRuntimeNames(UnitTester $I): void
  {
    $I->expectThrowable(InvalidArgumentException::class, static function (): void {
      AssegaiFactory::resolveRuntime('mystery');
    });
  }

  public function testOpenSwooleRuntimeRejectsUnsupportedSettings(UnitTester $I): void
  {
    $I->expectThrowable(InvalidArgumentException::class, static function (): void {
      new OpenSwooleHttpRuntime(settings: [
        'unsupportedThing' => true,
      ]);
    });
  }

  public function testOpenSwooleRuntimeRejectsInvalidBindingsAndNumericSettings(UnitTester $I): void
  {
    $I->expectThrowable(InvalidArgumentException::class, static function (): void {
      new OpenSwooleHttpRuntime(host: ' ', port: 9501);
    });

    $I->expectThrowable(InvalidArgumentException::class, static function (): void {
      new OpenSwooleHttpRuntime(host: '127.0.0.1', port: 0);
    });

    $I->expectThrowable(InvalidArgumentException::class, static function (): void {
      new OpenSwooleHttpRuntime(settings: [
        'workerNum' => 0,
      ]);
    });

    $I->expectThrowable(InvalidArgumentException::class, static function (): void {
      new OpenSwooleHttpRuntime(settings: [
        'enableCoroutine' => true,
      ]);
    });
  }

  public function testAppCanHydrateRequestScopeFromRuntimeContext(UnitTester $I): void
  {
    $_GET = ['path' => '/wrong-source', 'limit' => '999'];
    $_COOKIE = ['mode' => 'wrong'];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.99';
    $capturingEmitter = new class implements ResponseEmitterInterface {
      public string $body = '';
      public ?ResponseInterface $response = null;

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        $this->body = $body;
        $this->response = $response;
      }
    };

    $app = AssegaiFactory::create(RuntimeAwareAppModule::class);
    $app->setRuntimeRequestContext(new RuntimeRequestContext(
      server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/runtime-probe',
        'QUERY_STRING' => 'limit=25&lang=ny',
        'HTTP_HOST' => 'runtime.local',
        'REQUEST_SCHEME' => 'https',
        'REMOTE_ADDR' => '10.0.0.8',
      ],
      query: [
        'path' => '/runtime-probe',
        'limit' => '25',
        'lang' => 'ny',
      ],
      cookies: [
        'mode' => 'runtime',
      ],
    ));
    $app->setRuntimeResponseEmitter($capturingEmitter);

    $refreshRequestScope = new \ReflectionMethod($app, 'refreshRequestScope');
    $refreshRequestScope->invoke($app);

    $request = Request::resolveCurrent();

    $I->assertSame('/runtime-probe', $request->getPath());
    $I->assertSame(25, $request->getLimit());
    $I->assertSame('ny', $request->getLang());
    $I->assertSame('runtime', $request->getCookies('mode'));
    $I->assertSame('10.0.0.8', $request->getRemoteIp());
    $I->assertSame('10.0.0.8', $request->getConnectionAddress());
    $I->assertSame($capturingEmitter, RuntimeContext::get(ResponseEmitterInterface::class));

    $app->clearRuntimeOverrides();
  }

  public function testOpenSwooleResponseEmitterBridgesResponseMetadata(UnitTester $I): void
  {
    $target = new class {
      public ?int $status = null;
      /** @var array<string, string> */
      public array $headers = [];
      public string $body = '';

      public function isWritable(): bool
      {
        return true;
      }

      public function status(int $status): void
      {
        $this->status = $status;
      }

      public function header(string $name, string $value): void
      {
        $this->headers[$name] = $value;
      }

      public function end(string $body): void
      {
        $this->body = $body;
      }
    };

    $emitter = new OpenSwooleResponseEmitter($target);
    $response = HttpResponse::create();
    $response->setStatus(201);
    $response->setHeader('X-Runtime', 'openswoole');
    $response->setRawJsonBody(['ok' => true]);

    $emitter->emit('{"ok":true}', $response);

    $I->assertSame(201, $target->status);
    $I->assertSame('openswoole', $target->headers['X-Runtime'] ?? null);
    $I->assertSame('application/json', $target->headers['Content-Type'] ?? null);
    $I->assertSame('{"ok":true}', $target->body);
  }

  public function testOpenSwooleResponseEmitterUsesNativeFileStreaming(UnitTester $I): void
  {
    $target = new class {
      public ?int $status = null;
      /** @var array<string, string> */
      public array $headers = [];
      public ?string $filename = null;
      public bool $writable = true;

      public function isWritable(): bool
      {
        return $this->writable;
      }

      public function status(int $status): void
      {
        $this->status = $status;
      }

      public function header(string $name, string $value): void
      {
        $this->headers[$name] = $value;
      }

      public function sendfile(string $filename): bool
      {
        $this->filename = $filename;
        $this->writable = false;
        return true;
      }
    };

    $emitter = new OpenSwooleResponseEmitter($target);
    $response = HttpResponse::create();
    $response->setHeader('Content-Type', 'application/pdf');
    $response->setHeader('Content-Length', '10485760');

    $emitter->emitFile('/srv/public/manual.pdf', $response);

    $I->assertSame(200, $target->status);
    $I->assertSame('application/pdf', $target->headers['Content-Type'] ?? null);
    $I->assertSame('10485760', $target->headers['Content-Length'] ?? null);
    $I->assertSame('/srv/public/manual.pdf', $target->filename);
    $I->assertFalse($target->writable);
  }

  public function testCurrentFrameworkObjectsPreferRuntimeContext(UnitTester $I): void
  {
    $request = Request::createFromRuntimeContext(new RuntimeRequestContext(
      server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/runtime-context',
        'QUERY_STRING' => '',
        'REQUEST_SCHEME' => 'http',
      ],
      query: [
        'path' => '/runtime-context',
      ],
    ));
    $response = HttpResponse::create();
    $responder = Responder::create();

    RuntimeContext::set(Request::class, $request);
    RuntimeContext::set(HttpResponse::class, $response);
    RuntimeContext::set(Responder::class, $responder);

    $I->assertSame($request, Request::resolveCurrent());
    $I->assertSame($request, Request::current());
    $I->assertSame($response, HttpResponse::resolveCurrent());
    $I->assertSame($response, HttpResponse::current());
    $I->assertSame($responder, Responder::resolveCurrent());
    $I->assertSame($responder, Responder::current());
  }

  public function testLifecycleHooksRunOnceAndSkipRequestScopedProviders(UnitTester $I): void
  {
    $app = AssegaiFactory::create(\Tests\Runtime\LifecycleAwareAppModule::class);
    $prepareApplicationGraph = new \ReflectionMethod($app, 'prepareApplicationGraph');
    $prepareApplicationGraph->invoke($app);
    $prepareApplicationGraph->invoke($app);

    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$moduleInitCalls);
    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$applicationBootstrapCalls);
    $I->assertSame(0, \Tests\Runtime\LifecycleCounters::$requestScopedBootstrapCalls);
  }

  public function testShutdownHooksRunOnce(UnitTester $I): void
  {
    $app = AssegaiFactory::create(\Tests\Runtime\LifecycleAwareAppModule::class);

    $app->boot();
    $app->shutdown();
    $app->shutdown();

    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$applicationShutdownCalls);
  }

  public function testAppRunInvokesShutdownHooksForNonOpenSwooleRuntimes(UnitTester $I): void
  {
    $capturingEmitter = new class implements ResponseEmitterInterface {
      public string $body = '';
      public ?ResponseInterface $response = null;

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        $this->body = $body;
        $this->response = $response;
      }
    };

    $runtime = new class implements HttpRuntimeInterface {
      public function getName(): string
      {
        return 'test-runtime';
      }

      public function run(AppInterface $app, callable $handler): void
      {
        $handler();
      }
    };

    $app = AssegaiFactory::create(\Tests\Runtime\LifecycleAwareAppModule::class, $runtime);
    $app->setRuntimeRequestContext(new RuntimeRequestContext(
      server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/lifecycle-probe',
        'QUERY_STRING' => '',
        'HTTP_HOST' => 'runtime.local',
        'REQUEST_SCHEME' => 'http',
      ],
      query: [
        'path' => '/lifecycle-probe',
      ],
    ));
    $app->setRuntimeResponseEmitter($capturingEmitter);

    $app->run();

    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$moduleInitCalls);
    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$applicationBootstrapCalls);
    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$applicationShutdownCalls);
    $I->assertSame(200, $capturingEmitter->response?->getStatusCode());
    $I->assertSame(['ok' => true], json_decode($capturingEmitter->body, true));
  }

  public function testCorsPreflightsShortCircuitBeforeRoutingAndApplicationGraphPreparation(UnitTester $I): void
  {
    $capturingEmitter = new class implements ResponseEmitterInterface {
      public string $body = '';
      public ?ResponseInterface $response = null;

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        $this->body = $body;
        $this->response = $response;
      }
    };

    $app = AssegaiFactory::create(\Tests\Runtime\DummyAppModule::class);
    $app->enableCors([
      'origin' => ['http://localhost:5173'],
      'credentials' => true,
      'methods' => ['GET', 'POST', 'PATCH', 'DELETE'],
      'maxAge' => 600,
    ]);
    $app->setRuntimeRequestContext(new RuntimeRequestContext(
      server: [
        'REQUEST_METHOD' => 'OPTIONS',
        'REQUEST_URI' => '/missing-route',
        'QUERY_STRING' => '',
        'HTTP_HOST' => 'api.localhost',
        'REQUEST_SCHEME' => 'http',
        'HTTP_ORIGIN' => 'http://localhost:5173',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PATCH',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Content-Type, Authorization',
      ],
      query: ['path' => '/missing-route'],
    ));
    $app->setRuntimeResponseEmitter($capturingEmitter);

    $app->run();

    $I->assertSame(204, $capturingEmitter->response?->getStatusCode());
    $I->assertSame('', $capturingEmitter->body);
    $I->assertSame('0', $capturingEmitter->response?->getHeader('Content-Length'));
    $I->assertSame(
      'http://localhost:5173',
      $capturingEmitter->response?->getHeader('Access-Control-Allow-Origin')
    );
    $I->assertSame('true', $capturingEmitter->response?->getHeader('Access-Control-Allow-Credentials'));
    $I->assertSame('600', $capturingEmitter->response?->getHeader('Access-Control-Max-Age'));
    $I->assertSame(0, $this->readProtectedProperty($app, 'applicationGraphBuildCount'));
    $I->assertSame(0, $this->readProtectedProperty($app, 'middlewareBuildCount'));
  }

  public function testCorsHeadersSurviveFrameworkErrorResponseResets(UnitTester $I): void
  {
    $capturingEmitter = new class implements ResponseEmitterInterface {
      public string $body = '';
      public ?ResponseInterface $response = null;

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        $this->body = $body;
        $this->response = $response;
      }
    };

    $app = AssegaiFactory::create(WorkerErrorProbeAppModule::class);
    $app->enableCors(static function (RequestInterface $request): array|false {
      if ($request->getPath() !== '/worker-error-probe/fail') {
        return false;
      }

      return [
        'origin' => ['https://console.example.com'],
        'credentials' => true,
      ];
    });
    $app->setRuntimeRequestContext(new RuntimeRequestContext(
      server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/worker-error-probe/fail',
        'QUERY_STRING' => '',
        'HTTP_HOST' => 'api.example.com',
        'REQUEST_SCHEME' => 'https',
        'HTTP_ORIGIN' => 'https://console.example.com',
      ],
      query: ['path' => '/worker-error-probe/fail'],
    ));
    $app->setRuntimeResponseEmitter($capturingEmitter);

    $app->run();

    $I->assertSame(500, $capturingEmitter->response?->getStatusCode());
    $I->assertSame(
      'https://console.example.com',
      $capturingEmitter->response?->getHeader('Access-Control-Allow-Origin')
    );
    $I->assertSame('true', $capturingEmitter->response?->getHeader('Access-Control-Allow-Credentials'));
    $I->assertSame('Origin', $capturingEmitter->response?->getHeader('Vary'));
    $I->assertNotSame('', $capturingEmitter->body);
  }

  public function testOpenSwooleRuntimeCanHandleAFullWorkerLifecycle(UnitTester $I): void
  {
    $request = new class {
      public array $server = [
        'request_method' => 'GET',
        'request_uri' => '/lifecycle-probe',
        'query_string' => '',
        'remote_addr' => '10.20.30.40',
        'server_protocol' => 'HTTP/1.1',
      ];
      public array $header = [
        'host' => 'runtime.local',
      ];
      public array $get = [
        'path' => '/lifecycle-probe',
      ];
      public array $post = [];
      public array $cookie = [];
      public array $files = [];

      public function rawContent(): string
      {
        return '';
      }
    };

    $response = new class {
      public ?int $status = null;
      /** @var array<string, string> */
      public array $headers = [];
      public string $body = '';
      public bool $writable = true;

      public function isWritable(): bool
      {
        return $this->writable;
      }

      public function status(int $status): void
      {
        $this->status = $status;
      }

      public function header(string $name, string $value): void
      {
        $this->headers[$name] = $value;
      }

      public function end(string $body): void
      {
        $this->body = $body;
        $this->writable = false;
      }
    };

    $server = new class($request, $response) implements OpenSwooleHttpServerInterface {
      /** @var array<string, mixed> */
      public array $settings = [];
      /** @var array<string, callable> */
      public array $handlers = [];

      public function __construct(
        private readonly object $request,
        private readonly object $response,
      )
      {
      }

      public function set(array $settings): void
      {
        $this->settings = $settings;
      }

      public function on(string $event, callable $handler): void
      {
        $this->handlers[$event] = $handler;
      }

      public function start(): void
      {
        ($this->handlers['workerStart'])();
        ($this->handlers['request'])($this->request, $this->response);
        ($this->handlers['workerExit'])();
      }
    };

    $factory = new class($server) implements OpenSwooleServerFactoryInterface {
      public function __construct(
        private readonly OpenSwooleHttpServerInterface $server,
      )
      {
      }

      public function create(string $host, int $port): OpenSwooleHttpServerInterface
      {
        return $this->server;
      }
    };

    $runtime = new OpenSwooleHttpRuntime(
      host: '127.0.0.1',
      port: 9514,
      settings: [
        'workerNum' => 2,
        'taskWorkerNum' => 1,
        'maxRequest' => 50,
        'enableCoroutine' => false,
        'hookFlags' => 'all',
      ],
      serverFactory: $factory,
    );

    $app = AssegaiFactory::create(\Tests\Runtime\LifecycleAwareAppModule::class, $runtime);
    $app->run();

    $I->assertSame(2, $server->settings['worker_num'] ?? null);
    $I->assertSame(1, $server->settings['task_worker_num'] ?? null);
    $I->assertSame(50, $server->settings['max_request'] ?? null);
    $I->assertFalse($server->settings['enable_coroutine'] ?? true);
    $I->assertArrayHasKey('hook_flags', $server->settings);
    $I->assertSame(200, $response->status);
    $I->assertSame('application/json', $response->headers['Content-Type'] ?? null);
    $I->assertSame(['ok' => true], json_decode($response->body, true));
    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$moduleInitCalls);
    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$applicationBootstrapCalls);
    $I->assertSame(1, \Tests\Runtime\LifecycleCounters::$applicationShutdownCalls);
    $I->assertSame(0, \Tests\Runtime\LifecycleCounters::$requestScopedBootstrapCalls);
    $I->assertSame(1, $this->readProtectedProperty($app, 'applicationGraphBuildCount'));
    $I->assertSame(1, $this->readProtectedProperty($app, 'middlewareBuildCount'));
    $I->assertNull(RuntimeContext::get(Request::class));
    $I->assertNull(RuntimeContext::get(HttpResponse::class));
    $I->assertNull(RuntimeContext::get(Responder::class));
  }


  public function testOpenSwooleRuntimeKeepsSequentialWorkerRequestsIsolated(UnitTester $I): void
  {
    $requests = [
      $this->createFakeOpenSwooleRequest(
        path: '/runtime-probe',
        queryString: 'limit=10&lang=fr',
        query: [
          'path' => '/runtime-probe',
          'limit' => '10',
          'lang' => 'fr',
        ],
        cookies: [
          'mode' => 'first',
        ],
        remoteAddress: '10.20.30.51',
      ),
      $this->createFakeOpenSwooleRequest(
        path: '/runtime-probe',
        queryString: 'limit=25&lang=ny',
        query: [
          'path' => '/runtime-probe',
          'limit' => '25',
          'lang' => 'ny',
        ],
        cookies: [
          'mode' => 'second',
        ],
        remoteAddress: null,
      ),
      $this->createFakeOpenSwooleRequest(
        path: '/runtime-probe/session/write',
        queryString: '',
        query: [],
        remoteAddress: '10.20.30.53',
      ),
      $this->createFakeOpenSwooleRequest(
        path: '/runtime-probe/session/read',
        queryString: '',
        query: [],
        remoteAddress: '10.20.30.54',
      ),
      $this->createFakeOpenSwooleRequest(
        path: '/runtime-probe/session/regenerate',
        queryString: '',
        query: [],
        remoteAddress: '10.20.30.55',
      ),
    ];
    $responses = [
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
    ];

    $requests[1]->header['x-forwarded-for'] = '198.51.100.8';

    $server = new class($requests, $responses) implements OpenSwooleHttpServerInterface {
      /** @var array<string, mixed> */
      public array $settings = [];
      /** @var array<string, callable> */
      public array $handlers = [];

      /**
       * @param array<int, object> $requests
       * @param array<int, object> $responses
       */
      public function __construct(
        private readonly array $requests,
        private readonly array $responses,
      )
      {
      }

      public function set(array $settings): void
      {
        $this->settings = $settings;
      }

      public function on(string $event, callable $handler): void
      {
        $this->handlers[$event] = $handler;
      }

      public function start(): void
      {
        ($this->handlers['workerStart'])();

        foreach ($this->requests as $index => $request) {
          ($this->handlers['request'])($request, $this->responses[$index]);
        }

        ($this->handlers['workerExit'])();
      }
    };

    $runtime = new OpenSwooleHttpRuntime(
      host: '127.0.0.1',
      port: 9517,
      settings: [
        'workerNum' => 2,
      ],
      serverFactory: $this->createFakeOpenSwooleFactory($server),
    );

    $app = AssegaiFactory::create(RuntimeAwareAppModule::class, $runtime);
    $app->run();

    $firstPayload = json_decode($responses[0]->body, true);
    $secondPayload = json_decode($responses[1]->body, true);
    $sessionWritePayload = json_decode($responses[2]->body, true);
    $sessionReadPayload = json_decode($responses[3]->body, true);
    $sessionRegeneratePayload = json_decode($responses[4]->body, true);

    $I->assertSame(200, $responses[0]->status);
    $I->assertSame(200, $responses[1]->status);
    $I->assertSame('application/json', $responses[0]->headers['Content-Type'] ?? null);
    $I->assertSame('application/json', $responses[1]->headers['Content-Type'] ?? null);
    $I->assertSame([
      'path' => '/runtime-probe',
      'limit' => 10,
      'lang' => 'fr',
      'cookie' => 'first',
      'remote_ip' => '10.20.30.51',
      'connection_address' => '10.20.30.51',
    ], $firstPayload);
    $I->assertSame([
      'path' => '/runtime-probe',
      'limit' => 25,
      'lang' => 'ny',
      'cookie' => 'second',
      'remote_ip' => '127.0.0.1',
      'connection_address' => null,
    ], $secondPayload);
    $I->assertSame(['stored' => 'alice'], $sessionWritePayload);
    $I->assertSame(['principal' => null], $sessionReadPayload);
    $I->assertStringContainsString('HttpOnly', $responses[2]->headers['Set-Cookie'] ?? '');
    $I->assertStringContainsString('SameSite=Lax', $responses[2]->headers['Set-Cookie'] ?? '');
    $I->assertNotSame($sessionRegeneratePayload['previous'], $sessionRegeneratePayload['current']);
    $I->assertStringStartsWith(
      session_name() . '=' . rawurlencode($sessionRegeneratePayload['current']) . ';',
      $responses[4]->headers['Set-Cookie'] ?? ''
    );
    $I->assertSame(1, $this->readProtectedProperty($app, 'applicationGraphBuildCount'));
    $I->assertSame(1, $this->readProtectedProperty($app, 'middlewareBuildCount'));
    $I->assertNull(RuntimeContext::get(Request::class));
    $I->assertNull(RuntimeContext::get(HttpResponse::class));
    $I->assertNull(RuntimeContext::get(Responder::class));
  }

  public function testHostSessionsAcceptOnlyTheirOwnIdsAndRestorePhpState(UnitTester $I): void
  {
    $state = sys_get_temp_dir() . '/assegai-host-session-' . bin2hex(random_bytes(8));
    mkdir($state, 0700);
    mkdir($state . '/config', 0700);
    mkdir($state . '/source/Views', 0700, true);
    file_put_contents($state . '/source/Views/session-probe.php', <<<'PHP'
<span><?= $_SESSION['principal'] ?? 'anonymous' ?>|<?= session_name() ?>|<?= session_status() === PHP_SESSION_ACTIVE ? 'active' : 'closed' ?></span>
PHP);
    file_put_contents($state . '/config/auth.php', <<<'PHP'
<?php return ['session' => [
  'name' => 'PublicSession',
  'cookieSameSite' => 'Strict',
  'hosts' => [
    'admin.example.test' => ['name' => 'AdminSession', 'namespace' => 'admin', 'cookieSecure' => true],
    'api.example.test' => ['enabled' => false],
  ],
]];
PHP);
    $initialSessionName = session_name();
    $initialSavePath = session_save_path();
    $initialCookieParameters = session_get_cookie_params();
    $initialSessionId = session_id();
    $hadSessionData = array_key_exists('_SESSION', $GLOBALS);
    $originalSessionData = $_SESSION ?? null;
    $_SESSION = ['outside_request' => true];
    $app = AssegaiFactory::create(
      RuntimeAwareAppModule::class,
      runtime: new class extends PhpHttpRuntime {
        public function getName(): string
        {
          return 'test-worker';
        }
      },
      paths: new ApplicationPaths(
        $this->workingDirectory,
        configurationDirectory: $state . '/config',
        stateDirectory: $state,
        environmentFile: null,
        sourceDirectory: $state . '/source',
      ),
    );
    $emitter = new class implements ResponseEmitterInterface {
      public string $body = '';
      public string $cookie = '';

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        $this->body = $body;
        $this->cookie = $response?->getHeader('Set-Cookie') ?? '';
      }
    };
    $app->setRuntimeResponseEmitter($emitter);
    $request = static function (string $host, string $action, array $cookies = []) use ($app, $emitter): array {
      $app->setRuntimeRequestContext(new RuntimeRequestContext(server: [
        'HTTP_HOST' => $host,
        'REQUEST_URI' => '/runtime-probe/session/' . $action,
        'REQUEST_METHOD' => 'GET',
        'REQUEST_SCHEME' => 'http',
      ], cookies: $cookies));
      $app->run();
      $body = $action === 'view' ? $emitter->body : json_decode($emitter->body, true, flags: JSON_THROW_ON_ERROR);
      return [$body, $emitter->cookie];
    };
    try {
      [, $public] = $request('public.example.test', 'write');
      [, $admin] = $request('ADMIN.EXAMPLE.TEST.:8080', 'write');
      $I->assertStringStartsWith('PublicSession=', $public);
      $I->assertStringContainsString('SameSite=Strict', $public);
      $I->assertStringStartsWith('AdminSession=', $admin);
      $I->assertStringContainsString('Secure; HttpOnly; SameSite=Lax', $admin);
      $I->assertStringNotContainsString('Domain=', $admin);
      $publicId = explode(';', substr($public, strlen('PublicSession=')), 2)[0];
      $adminId = explode(';', substr($admin, strlen('AdminSession=')), 2)[0];
      $I->assertNotSame($publicId, $adminId);

      $I->assertSame([['principal' => 'alice'], ''], $request('admin.example.test', 'read', ['AdminSession' => $adminId]));
      $I->assertSame([['principal' => 'alice'], ''], $request('public.example.test', 'read', ['PublicSession' => $publicId]));
      [$adminView, $adminViewCookie] = $request('admin.example.test', 'view', ['AdminSession' => $adminId]);
      [$publicView, $publicViewCookie] = $request('public.example.test', 'view', ['PublicSession' => $publicId]);
      $I->assertStringContainsString('<span>alice|AdminSession|closed</span>', $adminView);
      $I->assertStringContainsString('<span>alice|PublicSession|closed</span>', $publicView);
      $I->assertSame('', $adminViewCookie);
      $I->assertSame('', $publicViewCookie);
      [$adminReplay, $newAdmin] = $request('admin.example.test', 'read', ['AdminSession' => $publicId]);
      [$publicReplay, $newPublic] = $request('public.example.test', 'read', ['PublicSession' => $adminId]);
      $I->assertSame(['principal' => null], $adminReplay);
      $I->assertSame(['principal' => null], $publicReplay);
      $I->assertStringNotContainsString('AdminSession=' . $publicId . ';', $newAdmin);
      $I->assertStringNotContainsString('PublicSession=' . $adminId . ';', $newPublic);
      $I->assertSame([['principal' => null], ''], $request('api.example.test', 'read', [
        'PublicSession' => $publicId, 'AdminSession' => $adminId,
      ]));
      $I->assertSame($initialSessionName, session_name());
      $I->assertSame($initialSavePath, session_save_path());
      $I->assertSame($initialCookieParameters, session_get_cookie_params());
      $I->assertSame($initialSessionId, session_id());
      $I->assertSame(PHP_SESSION_NONE, session_status());
      $I->assertSame(['outside_request' => true], $_SESSION);
    } finally {
      if ($hadSessionData) {
        $_SESSION = $originalSessionData;
      } else {
        unset($_SESSION);
      }
      restore_error_handler();
      restore_exception_handler();
      $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($state, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST,
      );
      foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
      }
      rmdir($state);
    }
  }


  public function testOpenSwooleRuntimeCanRecoverFromAFailedRequestAndServeALaterOne(UnitTester $I): void
  {
    $requests = [
      $this->createFakeOpenSwooleRequest(
        path: '/worker-error-probe/ok',
        queryString: 'limit=5',
        query: [
          'path' => '/worker-error-probe/ok',
          'limit' => '5',
        ],
        cookies: [
          'mode' => 'first',
        ],
        remoteAddress: '10.20.30.61',
      ),
      $this->createFakeOpenSwooleRequest(
        path: '/worker-error-probe/fail',
        queryString: '',
        query: [
          'path' => '/worker-error-probe/fail',
        ],
        remoteAddress: '10.20.30.62',
      ),
      $this->createFakeOpenSwooleRequest(
        path: '/worker-error-probe/ok',
        queryString: 'limit=7',
        query: [
          'path' => '/worker-error-probe/ok',
          'limit' => '7',
        ],
        cookies: [
          'mode' => 'third',
        ],
        remoteAddress: '10.20.30.63',
      ),
    ];
    $responses = [
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
    ];

    $server = new class($requests, $responses) implements OpenSwooleHttpServerInterface {
      /** @var array<string, mixed> */
      public array $settings = [];
      /** @var array<string, callable> */
      public array $handlers = [];

      /**
       * @param array<int, object> $requests
       * @param array<int, object> $responses
       */
      public function __construct(
        private readonly array $requests,
        private readonly array $responses,
      )
      {
      }

      public function set(array $settings): void
      {
        $this->settings = $settings;
      }

      public function on(string $event, callable $handler): void
      {
        $this->handlers[$event] = $handler;
      }

      public function start(): void
      {
        ($this->handlers['workerStart'])();

        foreach ($this->requests as $index => $request) {
          ($this->handlers['request'])($request, $this->responses[$index]);
        }

        ($this->handlers['workerExit'])();
      }
    };

    $runtime = new OpenSwooleHttpRuntime(
      host: '127.0.0.1',
      port: 9518,
      settings: [
        'workerNum' => 1,
      ],
      serverFactory: $this->createFakeOpenSwooleFactory($server),
    );

    $app = AssegaiFactory::create(WorkerErrorProbeAppModule::class, $runtime);
    $app->run();

    $firstPayload = json_decode($responses[0]->body, true);
    $thirdPayload = json_decode($responses[2]->body, true);

    $I->assertSame(200, $responses[0]->status);
    $I->assertSame(500, $responses[1]->status);
    $I->assertSame(200, $responses[2]->status);
    $I->assertSame('application/json', $responses[0]->headers['Content-Type'] ?? null);
    $I->assertSame('text/html', $responses[1]->headers['Content-Type'] ?? null);
    $I->assertSame('application/json', $responses[2]->headers['Content-Type'] ?? null);
    $I->assertSame([
      'path' => '/worker-error-probe/ok',
      'limit' => 5,
      'cookie' => 'first',
    ], $firstPayload);
    $I->assertSame([
      'path' => '/worker-error-probe/ok',
      'limit' => 7,
      'cookie' => 'third',
    ], $thirdPayload);
    $I->assertNotSame('Worker probe failure', trim($responses[1]->body));
    $I->assertTrue(
      str_contains(strtolower($responses[1]->body), '<html')
      || str_contains(strtolower($responses[1]->body), '<!doctype html')
    );
    $I->assertSame(1, $this->readProtectedProperty($app, 'applicationGraphBuildCount'));
    $I->assertSame(1, $this->readProtectedProperty($app, 'middlewareBuildCount'));
    $I->assertNull(RuntimeContext::get(Request::class));
    $I->assertNull(RuntimeContext::get(HttpResponse::class));
    $I->assertNull(RuntimeContext::get(Responder::class));
  }

  public function testGlobalPipesRunOncePerRegistrationForEachBoundInput(UnitTester $I): void
  {
    file_put_contents($this->appConfigFile, "<?php return ['session' => ['enabled' => false]];");
    $first = new class implements IPipeTransform {
      public array $seen = [];
      public string $suffix = 'A';

      public function transform(mixed $value, array|\stdClass|null $metaData = null): mixed
      {
        $this->seen[] = $value;
        return $value . $this->suffix;
      }
    };
    $second = clone $first;
    $second->suffix = 'B';
    $app = AssegaiFactory::create(RuntimeAwareAppModule::class);
    $app->useGlobalPipes($first)->useGlobalPipes([$second]);
    $app->setRuntimeRequestContext(new RuntimeRequestContext(
      server: [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/pipe-probe/17/logo?search=blue',
        'HTTP_HOST' => 'music.example.com',
        'CONTENT_TYPE' => 'application/json',
      ],
      query: ['search' => 'blue'],
      rawBody: '{"label":"icon","ignored":"other"}',
    ));

    ob_start();
    try {
      $app->run();
      $response = (string)ob_get_contents();
    } finally {
      ob_end_clean();
      $app->clearRuntimeOverrides();
    }

    $I->assertSame(['music', '17', 'logo', 'blue', 'icon'], $first->seen);
    $I->assertSame(['musicA', '17A', 'logoA', 'blueA', 'iconA'], $second->seen);
    $I->assertSame(
      ['musicAB', '17AB', 'logoAB', 'blueAB', 'iconAB', '/pipe-probe/17/logo'],
      json_decode($response, true, flags: JSON_THROW_ON_ERROR),
    );
  }

  public function testStandardPhpRejectsMalformedJsonAndAllowsStatelessRequests(UnitTester $I): void
  {
    file_put_contents($this->appConfigFile, "<?php return ['session' => ['enabled' => false]];");
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['CONTENT_TYPE'] = 'application/json; charset=UTF-8';
    $_SERVER['REQUEST_URI'] = '/runtime-probe/json';

    foreach (['{' => 400, '{"scalar":"123","score":42}' => 201] as $body => $status) {
      $app = AssegaiFactory::create(RuntimeAwareAppModule::class);
      $app->setRuntimeRequestContext(new RuntimeRequestContext(server: $_SERVER, rawBody: $body));

      ob_start();
      try {
        $app->run();
        $response = (string)ob_get_contents();
      } finally {
        ob_end_clean();
      }

      $I->assertSame($status, http_response_code());
      if ($status === 400) {
        $I->assertStringContainsString('Invalid JSON request body.', $response);
      } else {
        $I->assertSame(
          ['body' => ['scalar' => '123', 'score' => 42], 'session_active' => false],
          json_decode($response, true, flags: JSON_THROW_ON_ERROR),
        );
      }
    }
  }

  public function testGlobalPipesKeepWorkerRequestsIsolatedAfterARejection(UnitTester $I): void
  {
    file_put_contents($this->appConfigFile, "<?php return ['session' => ['enabled' => false]];");
    $requests = [];
    $responses = [];
    foreach (['first', 'rejected', 'last'] as $tenant) {
      $request = $this->createFakeOpenSwooleRequest(
        "/pipe-probe/$tenant-id/$tenant-slug", "search=$tenant-query", ['search' => "$tenant-query"],
        method: 'POST', rawBody: json_encode(['label' => "$tenant-body"], JSON_THROW_ON_ERROR),
      );
      $request->header['host'] = "$tenant.example.com";
      $requests[] = $request;
      $responses[] = $this->createFakeOpenSwooleResponse();
    }
    $pipe = new class implements IPipeTransform {
      public array $seen = [];

      public function transform(mixed $value, array|\stdClass|null $metaData = null): mixed
      {
        $this->seen[] = $value;
        if ($value === 'rejected-query') {
          throw new \Assegai\Core\Exceptions\Http\BadRequestException('Invalid search.');
        }
        return $value;
      }
    };
    $app = AssegaiFactory::create(RuntimeAwareAppModule::class, $this->createWorkerRuntime($requests, $responses));
    $app->useGlobalPipes($pipe)->run();

    $I->assertSame([201, 400, 201], array_column($responses, 'status'));
    $I->assertSame([
      'first', 'first-id', 'first-slug', 'first-query', 'first-body',
      'rejected', 'rejected-id', 'rejected-slug', 'rejected-query',
      'last', 'last-id', 'last-slug', 'last-query', 'last-body',
    ], $pipe->seen);
    $I->assertSame([
      'last', 'last-id', 'last-slug', 'last-query', 'last-body', '/pipe-probe/last-id/last-slug',
    ], json_decode($responses[2]->body, true, flags: JSON_THROW_ON_ERROR));
    $I->assertSame(1, $this->readProtectedProperty($app, 'applicationGraphBuildCount'));
    $I->assertNull(RuntimeContext::get(Request::class));
  }

  public function testOpenSwooleRejectsMalformedJsonWithoutStartingSessions(UnitTester $I): void
  {
    file_put_contents($this->appConfigFile, "<?php return ['session' => ['enabled' => false]];");
    $requests = [
      $this->createFakeOpenSwooleRequest(
        '/runtime-probe/json', '', [], method: 'POST', rawBody: '{"score":1}'
      ),
      $this->createFakeOpenSwooleRequest(
        '/runtime-probe/ignore-json', '', [], method: 'POST', rawBody: '{'
      ),
      $this->createFakeOpenSwooleRequest(
        '/runtime-probe/ignore-json', '', [], method: 'POST', rawBody: '{"broken":'
      ),
      $this->createFakeOpenSwooleRequest(
        '/runtime-probe/json', '', [], method: 'POST', rawBody: '"123"'
      ),
    ];
    $responses = [
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
      $this->createFakeOpenSwooleResponse(),
    ];
    $runtime = $this->createWorkerRuntime($requests, $responses);
    $app = AssegaiFactory::create(RuntimeAwareAppModule::class, $runtime);
    $app->enableCors(static function (RequestInterface $request): array {
      if ($request->getHeader('X-Inspect-Body') !== '') {
        $request->getBody();
      }
      return ['origin' => ['https://console.example.com']];
    });
    $requests[1]->header['origin'] = 'https://console.example.com';
    $requests[2]->header['x-inspect-body'] = 'true';
    $app->run();

    $I->assertSame([201, 400, 400, 201], array_column($responses, 'status'));
    $I->assertStringContainsString('Invalid JSON request body.', $responses[1]->body);
    $I->assertStringContainsString('Invalid JSON request body.', $responses[2]->body);
    $I->assertSame('https://console.example.com', $responses[1]->headers['Access-Control-Allow-Origin'] ?? null);
    $I->assertSame(['body' => ['score' => 1], 'session_active' => false], json_decode($responses[0]->body, true));
    $I->assertSame(['body' => ['scalar' => '123'], 'session_active' => false], json_decode($responses[3]->body, true));
    foreach ($responses as $response) {
      $I->assertArrayNotHasKey('Set-Cookie', $response->headers);
    }
  }

  public function testOpenSwooleRuntimeCanResolveNumericHookFlagListsIntoBitmasks(UnitTester $I): void
  {
    $expectedHookFlags = 4 | 8;
    $request = new class {
      public array $server = [
        'request_method' => 'GET',
        'request_uri' => '/runtime-probe',
        'query_string' => '',
        'remote_addr' => '10.20.30.44',
        'server_protocol' => 'HTTP/1.1',
      ];
      public array $header = [
        'host' => 'runtime.local',
      ];
      public array $get = [
        'path' => '/runtime-probe',
      ];
      public array $post = [];
      public array $cookie = [];
      public array $files = [];

      public function rawContent(): string
      {
        return '';
      }
    };

    $response = new class {
      public ?int $status = null;
      /** @var array<string, string> */
      public array $headers = [];
      public string $body = '';
      public bool $writable = true;

      public function isWritable(): bool
      {
        return $this->writable;
      }

      public function status(int $status): void
      {
        $this->status = $status;
      }

      public function header(string $name, string $value): void
      {
        $this->headers[$name] = $value;
      }

      public function end(string $body): void
      {
        $this->body = $body;
        $this->writable = false;
      }
    };

    $server = new class($request, $response) implements OpenSwooleHttpServerInterface {
      /** @var array<string, mixed> */
      public array $settings = [];
      /** @var array<string, callable> */
      public array $handlers = [];

      public function __construct(
        private readonly object $request,
        private readonly object $response,
      )
      {
      }

      public function set(array $settings): void
      {
        $this->settings = $settings;
      }

      public function on(string $event, callable $handler): void
      {
        $this->handlers[$event] = $handler;
      }

      public function start(): void
      {
        ($this->handlers['request'])($this->request, $this->response);
      }
    };

    $factory = new class($server) implements OpenSwooleServerFactoryInterface {
      public function __construct(
        private readonly OpenSwooleHttpServerInterface $server,
      )
      {
      }

      public function create(string $host, int $port): OpenSwooleHttpServerInterface
      {
        return $this->server;
      }
    };

    $runtime = new OpenSwooleHttpRuntime(
      host: '127.0.0.1',
      port: 9516,
      settings: [
        'hookFlags' => [4, 8],
      ],
      serverFactory: $factory,
    );

    $app = AssegaiFactory::create(RuntimeAwareAppModule::class, $runtime);
    $app->run();

    $I->assertSame($expectedHookFlags, $server->settings['hook_flags'] ?? null);
    $I->assertSame(200, $response->status);
  }

  public function testOpenSwooleRuntimeCanResolveHookFlagListsIntoBitmasks(UnitTester $I): void
  {
    if (!defined('SWOOLE_HOOK_FILE')) {
      define('SWOOLE_HOOK_FILE', 4);
    }

    if (!defined('SWOOLE_HOOK_SLEEP')) {
      define('SWOOLE_HOOK_SLEEP', 8);
    }

    $expectedHookFlags = constant('SWOOLE_HOOK_FILE') | constant('SWOOLE_HOOK_SLEEP');
    $request = new class {
      public array $server = [
        'request_method' => 'GET',
        'request_uri' => '/runtime-probe',
        'query_string' => '',
        'remote_addr' => '10.20.30.42',
        'server_protocol' => 'HTTP/1.1',
      ];
      public array $header = [
        'host' => 'runtime.local',
      ];
      public array $get = [
        'path' => '/runtime-probe',
      ];
      public array $post = [];
      public array $cookie = [];
      public array $files = [];

      public function rawContent(): string
      {
        return '';
      }
    };

    $response = new class {
      public ?int $status = null;
      /** @var array<string, string> */
      public array $headers = [];
      public string $body = '';
      public bool $writable = true;

      public function isWritable(): bool
      {
        return $this->writable;
      }

      public function status(int $status): void
      {
        $this->status = $status;
      }

      public function header(string $name, string $value): void
      {
        $this->headers[$name] = $value;
      }

      public function end(string $body): void
      {
        $this->body = $body;
        $this->writable = false;
      }
    };

    $server = new class($request, $response) implements OpenSwooleHttpServerInterface {
      /** @var array<string, mixed> */
      public array $settings = [];
      /** @var array<string, callable> */
      public array $handlers = [];

      public function __construct(
        private readonly object $request,
        private readonly object $response,
      )
      {
      }

      public function set(array $settings): void
      {
        $this->settings = $settings;
      }

      public function on(string $event, callable $handler): void
      {
        $this->handlers[$event] = $handler;
      }

      public function start(): void
      {
        ($this->handlers['request'])($this->request, $this->response);
      }
    };

    $factory = new class($server) implements OpenSwooleServerFactoryInterface {
      public function __construct(
        private readonly OpenSwooleHttpServerInterface $server,
      )
      {
      }

      public function create(string $host, int $port): OpenSwooleHttpServerInterface
      {
        return $this->server;
      }
    };

    $runtime = new OpenSwooleHttpRuntime(
      host: '127.0.0.1',
      port: 9516,
      settings: [
        'hookFlags' => ['file', 'sleep'],
      ],
      serverFactory: $factory,
    );

    $app = AssegaiFactory::create(RuntimeAwareAppModule::class, $runtime);
    $app->run();

    $I->assertSame($expectedHookFlags, $server->settings['hook_flags'] ?? null);
    $I->assertSame(200, $response->status);
  }

  public function testOpenSwooleRuntimeRoutesEscapedHandlerFailuresThroughFrameworkHandlers(UnitTester $I): void
  {
    $request = new class {
      public array $server = [
        'request_method' => 'GET',
        'request_uri' => '/runtime-failure',
        'query_string' => '',
        'remote_addr' => '10.20.30.41',
        'server_protocol' => 'HTTP/1.1',
      ];
      public array $header = [
        'host' => 'runtime.local',
      ];
      public array $get = [
        'path' => '/runtime-failure',
      ];
      public array $post = [];
      public array $cookie = [];
      public array $files = [];

      public function rawContent(): string
      {
        return '';
      }
    };

    $response = new class {
      public ?int $status = null;
      /** @var array<string, string> */
      public array $headers = [];
      public string $body = '';
      public bool $writable = true;

      public function isWritable(): bool
      {
        return $this->writable;
      }

      public function status(int $status): void
      {
        $this->status = $status;
      }

      public function header(string $name, string $value): void
      {
        $this->headers[$name] = $value;
      }

      public function end(string $body): void
      {
        $this->body = $body;
        $this->writable = false;
      }
    };

    $server = new class($request, $response) implements OpenSwooleHttpServerInterface {
      /** @var array<string, mixed> */
      public array $settings = [];
      /** @var array<string, callable> */
      public array $handlers = [];

      public function __construct(
        private readonly object $request,
        private readonly object $response,
      )
      {
      }

      public function set(array $settings): void
      {
        $this->settings = $settings;
      }

      public function on(string $event, callable $handler): void
      {
        $this->handlers[$event] = $handler;
      }

      public function start(): void
      {
        ($this->handlers['request'])($this->request, $this->response);
      }
    };

    $factory = new class($server) implements OpenSwooleServerFactoryInterface {
      public function __construct(
        private readonly OpenSwooleHttpServerInterface $server,
      )
      {
      }

      public function create(string $host, int $port): OpenSwooleHttpServerInterface
      {
        return $this->server;
      }
    };

    $runtime = new OpenSwooleHttpRuntime(
      host: '127.0.0.1',
      port: 9515,
      settings: [],
      serverFactory: $factory,
    );

    $app = AssegaiFactory::create(\Tests\Runtime\DummyAppModule::class, $runtime);

    $runtime->run($app, static function (): void {
      throw new \RuntimeException('OpenSwoole failure');
    });

    $I->assertSame(500, $response->status);
    $I->assertSame('text/html', $response->headers['Content-Type'] ?? null);
    $I->assertNotSame('OpenSwoole failure', trim($response->body));
    $I->assertTrue(
      str_contains(strtolower($response->body), '<html')
      || str_contains(strtolower($response->body), '<!doctype html')
    );
    $I->assertNull(RuntimeContext::get(Request::class));
    $I->assertNull(RuntimeContext::get(HttpResponse::class));
    $I->assertNull(RuntimeContext::get(Responder::class));
  }

  public function testPublicResourceResolutionRejectsTraversalHiddenFilesAndUnsafeScriptLikeAssets(UnitTester $I): void
  {
    $publicDirectory = $this->workingDirectory . '/public';

    if (!is_dir($publicDirectory)) {
      @mkdir($publicDirectory, 0777, true);
    }

    $safeAsset = $publicDirectory . '/logo.png';
    $hiddenAsset = $publicDirectory . '/.private.txt';
    $scriptAsset = $publicDirectory . '/debug.php';
    $sourceAsset = $publicDirectory . '/debug.phps';
    $wellKnownDirectory = $publicDirectory . '/.well-known/acme-challenge';
    $wellKnownAsset = $wellKnownDirectory . '/token';
    $wellKnownOther = dirname($wellKnownDirectory) . '/fixture.txt';
    $alias = $publicDirectory . '/fixture-alias.txt';
    $acmeAlias = $wellKnownDirectory . '/alias';

    if (!is_dir($wellKnownDirectory)) {
      @mkdir($wellKnownDirectory, 0777, true);
    }

    file_put_contents($safeAsset, 'png-bytes');
    file_put_contents($hiddenAsset, 'hidden');
    file_put_contents($scriptAsset, "<?php echo 'leak';");
    file_put_contents($sourceAsset, '<?php echo "source";');
    file_put_contents($wellKnownAsset, 'acme-token');
    file_put_contents($wellKnownOther, 'well-known fixture');
    $hasAlias = @symlink($hiddenAsset, $alias);
    $hasAcmeAlias = @symlink($wellKnownAsset, $acmeAlias);

    $app = AssegaiFactory::createFromProject('Tests\\Runtime\\DummyAppModule', $this->workingDirectory);
    $resolvePublicResourcePath = new \ReflectionMethod($app, 'resolvePublicResourcePath');

    try {
      $resolvedSafeAsset = $resolvePublicResourcePath->invoke($app, '/logo.png');
      $resolvedHiddenAsset = $resolvePublicResourcePath->invoke($app, '/.private.txt');
      $resolvedScriptAsset = $resolvePublicResourcePath->invoke($app, '/debug.php');
      $resolvedSourceAsset = $resolvePublicResourcePath->invoke($app, '/debug.phps');
      $resolvedWellKnownAsset = $resolvePublicResourcePath->invoke($app, '/.well-known/acme-challenge/token');
      $resolvedTraversal = $resolvePublicResourcePath->invoke($app, '/../bootstrap.php');

      $I->assertSame(realpath($safeAsset), $resolvedSafeAsset);
      $I->assertFalse($resolvedHiddenAsset);
      $I->assertFalse($resolvedScriptAsset);
      $I->assertFalse($resolvedSourceAsset);
      $I->assertSame(realpath($wellKnownAsset), $resolvedWellKnownAsset);
      $I->assertFalse($resolvePublicResourcePath->invoke($app, '/.well-known/fixture.txt'));
      $I->assertFalse($resolvePublicResourcePath->invoke($app, '/.well-known/acme-challenge/token/'));
      if ($hasAlias) {
        $I->assertFalse($resolvePublicResourcePath->invoke($app, '/fixture-alias.txt'));
      }
      if ($hasAcmeAlias) {
        $I->assertFalse($resolvePublicResourcePath->invoke($app, '/.well-known/acme-challenge/alias'));
      }
      $I->assertFalse($resolvedTraversal);
    } finally {
      foreach ([$alias, $acmeAlias, $safeAsset, $hiddenAsset, $scriptAsset, $sourceAsset, $wellKnownAsset, $wellKnownOther] as $filename) {
        if (is_file($filename) || is_link($filename)) {
          unlink($filename);
        }
      }

      foreach ([$wellKnownDirectory, dirname($wellKnownDirectory)] as $directory) {
        if (is_dir($directory)) {
          @rmdir($directory);
        }
      }
    }
  }
  public function testStaticAssetsUseCorsDecoratedRuntimeFileEmission(UnitTester $I): void
  {
    $capturingEmitter = new class implements FileResponseEmitterInterface {
      public ?string $filename = null;
      public ?ResponseInterface $response = null;

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        throw new \LogicException('Static assets must use file emission.');
      }

      public function emitFile(string $filename, ?ResponseInterface $response = null): void
      {
        $this->filename = $filename;
        $this->response = $response;
      }
    };
    $publicImagesDirectory = $this->workingDirectory . '/public/images';

    if (!is_dir($publicImagesDirectory)) {
      @mkdir($publicImagesDirectory, 0777, true);
    }

    $assetFilename = $publicImagesDirectory . '/binary-probe.png';
    $assetContents = "not-a-real-png<?php echo 'EXECUTED'; ?>tail";

    file_put_contents($assetFilename, $assetContents);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/images/binary-probe.png';
    $_SERVER['HTTP_ORIGIN'] = 'https://console.example.com';
    $_SERVER['HTTP_RANGE'] = 'bytes=0-4';
    $_GET['path'] = 'images/binary-probe.png';

    if (function_exists('header_remove')) {
      header_remove();
    }

    $app = AssegaiFactory::createFromProject('Tests\\Runtime\\DummyAppModule', $this->workingDirectory);
    $app->enableCors(['origin' => ['https://console.example.com']]);
    $app->setRuntimeResponseEmitter($capturingEmitter);
    $runDefaultHttpLifecycle = new \ReflectionMethod($app, 'runDefaultHttpLifecycle');

    try {
      $runDefaultHttpLifecycle->invoke($app);
    } finally {
      if (is_file($assetFilename)) {
        unlink($assetFilename);
      }

      unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_RANGE']);

      if (function_exists('header_remove')) {
        header_remove();
      }
    }

    $I->assertSame($assetFilename, $capturingEmitter->filename);
    $I->assertSame((string)strlen($assetContents), $capturingEmitter->response?->getHeader('Content-Length'));
    $I->assertSame(200, $capturingEmitter->response?->getStatusCode());
    $I->assertFalse($capturingEmitter->response?->hasHeader('Accept-Ranges'));
    $I->assertSame('image/png', $capturingEmitter->response?->getHeader('Content-Type'));
    $I->assertSame('nosniff', $capturingEmitter->response?->getHeader('X-Content-Type-Options'));
    $I->assertSame(
      'https://console.example.com',
      $capturingEmitter->response?->getHeader('Access-Control-Allow-Origin')
    );
  }

  public function testPublicResourceRangesUseOneContractWithTheOpenSwooleEmitter(UnitTester $I): void
  {
    $publicDirectory = $this->workingDirectory . '/public';
    if (!is_dir($publicDirectory)) {
      mkdir($publicDirectory, 0777, true);
    }
    $asset = $publicDirectory . '/range-test.txt';
    $empty = $publicDirectory . '/empty-range-test.txt';
    $contents = '0123456789';
    file_put_contents($asset, $contents);
    file_put_contents($empty, '');
    $audio = [];
    foreach (['m4a' => 'audio/mp4', 'weba' => 'audio/webm'] as $extension => $type) {
      $filename = "quiet.$extension";
      $bytes = base64_decode(file_get_contents(dirname(__DIR__) . "/Support/Data/media/$filename.base64"), strict: true);
      $I->assertNotFalse($bytes);
      file_put_contents("$publicDirectory/$filename", $bytes);
      $audio[$filename] = [$bytes, $type];
    }
    $app = AssegaiFactory::createFromProject('Tests\\Runtime\\DummyAppModule', $this->workingDirectory);
    $app->enableCors(['origin' => ['https://console.example.com']]);
    $run = new \ReflectionMethod($app, 'runDefaultHttpLifecycle');
    $cases = [
      // Method, Range, status, Content-Range, Content-Length, emitted body.
      ['GET', '', 200, null, '10', $contents],
      ['GET', 'bytes=3-6', 206, 'bytes 3-6/10', '4', '3456'],
      ['GET', 'bytes=000-000', 206, 'bytes 0-0/10', '1', '0'],
      ['GET', 'Bytes=7-', 206, 'bytes 7-9/10', '3', '789'],
      ['GET', 'bytes=-2', 206, 'bytes 8-9/10', '2', '89'],
      ['GET', 'bytes=-9999999999999999999999', 206, 'bytes 0-9/10', '10', $contents],
      ['GET', 'bytes=9-9999999999999999999999', 206, 'bytes 9-9/10', '1', '9'],
      ['GET', 'bytes=10-', 416, 'bytes */10', '0', ''],
      ['GET', 'bytes=9999999999999999999999-', 416, 'bytes */10', '0', ''],
      ['GET', 'bytes=-0', 416, 'bytes */10', '0', ''],
      ['GET', 'bytes=0-1,4-5', 200, null, '10', $contents],
      ['GET', 'items=0-1', 200, null, '10', $contents],
      ['GET', 'bytes=-', 200, null, '10', $contents],
      ['GET', 'bytes=5-4', 200, null, '10', $contents],
      ['GET', 'bytes=0-' . str_repeat('9', 1024), 200, null, '10', $contents],
      ['GET', 'bytes=0-1', 200, null, '10', $contents, '"unknown-validator"'],
      ['HEAD', '', 200, null, '10', ''],
      ['HEAD', 'bytes=3-6', 200, null, '10', ''],
      ['GET', 'bytes=0-1', 416, 'bytes */0', '0', '', '', '/empty-range-test.txt'],
      ['GET', '', 200, null, '0', '', '', '/empty-range-test.txt'],
    ];
    foreach ($audio as $filename => [$bytes, $type]) {
      $cases[] = ['GET', '', 200, null, (string)strlen($bytes), $bytes, '', "/$filename", $type];
    }

    try {
      foreach ($cases as $case) {
        [$method, $header, $status, $contentRange, $size, $body, $ifRange, $path, $type] =
          $case + [6 => '', 7 => '/range-test.txt', 8 => 'text/plain'];
        $target = new class {
          public int $status = 0;
          public array $headers = [];
          public string $body = '';
          public ?array $fileArguments = null;

          public function status(int $status): void { $this->status = $status; }
          public function header(string $key, string $value): void { $this->headers[$key] = $value; }
          public function end(string $body): void { $this->body = $body; }
          public function sendfile(string $filename, int $offset = 0, int $length = 0): bool
          {
            $this->fileArguments = [$offset, $length];
            $this->body = $length === 0 ? file_get_contents($filename) : file_get_contents($filename, false, null, $offset, $length);
            return true;
          }
        };

        $app->setRuntimeRequestContext(new RuntimeRequestContext(
          server: [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $path,
            'HTTP_HOST' => 'localhost',
            'HTTP_ORIGIN' => 'https://console.example.com',
            'HTTP_RANGE' => $header,
            'HTTP_IF_RANGE' => $ifRange,
          ],
          query: ['path' => ltrim($path, '/')],
        ));
        $app->setRuntimeResponseEmitter(new OpenSwooleResponseEmitter($target));
        $run->invoke($app);

        $I->assertSame($status, $target->status, "$method $header");
        $I->assertSame('bytes', $target->headers['Accept-Ranges'] ?? null);
        $I->assertSame($type, $target->headers['Content-Type'] ?? null);
        $I->assertSame($size, $target->headers['Content-Length'] ?? null);
        $I->assertSame($contentRange, $target->headers['Content-Range'] ?? null);
        $I->assertSame('https://console.example.com', $target->headers['Access-Control-Allow-Origin'] ?? null);
        $I->assertSame($body, $target->body);
        if ($status === 206) {
          $I->assertNotNull($target->fileArguments);
          $I->assertSame((int)$size, $target->fileArguments[1]);
        } elseif ($body === '') {
          $I->assertNull($target->fileArguments);
        }
      }
    } finally {
      unlink($asset);
      unlink($empty);
      foreach (array_keys($audio) as $filename) {
        unlink("$publicDirectory/$filename");
      }
    }
  }

  private function createWorkerRuntime(array $requests, array $responses): OpenSwooleHttpRuntime
  {
    $server = new class($requests, $responses) implements OpenSwooleHttpServerInterface {
      private array $handlers = [];

      public function __construct(private array $requests, private array $responses)
      {
      }

      public function set(array $settings): void
      {
      }

      public function on(string $event, callable $handler): void
      {
        $this->handlers[$event] = $handler;
      }

      public function start(): void
      {
        ($this->handlers['workerStart'])();
        foreach ($this->requests as $index => $request) {
          ($this->handlers['request'])($request, $this->responses[$index]);
        }
        ($this->handlers['workerExit'])();
      }
    };
    return new OpenSwooleHttpRuntime(serverFactory: $this->createFakeOpenSwooleFactory($server));
  }

  private function createFakeOpenSwooleRequest(
    string $path,
    string $queryString,
    array $query,
    array $cookies = [],
    ?string $remoteAddress = '127.0.0.1',
    string $method = 'GET',
    string $rawBody = '',
  ): object
  {
    return new class($path, $queryString, $query, $cookies, $remoteAddress, $method, $rawBody) {
      public array $server;
      public array $header = [
        'host' => 'runtime.local',
      ];
      public array $get;
      public array $post = [];
      public array $cookie;
      public array $files = [];

      public function __construct(
        string $path,
        string $queryString,
        array $query,
        array $cookies,
        ?string $remoteAddress,
        string $method,
        private readonly string $rawBody,
      )
      {
        $this->server = [
          'request_method' => $method,
          'request_uri' => $path,
          'query_string' => $queryString,
          'server_protocol' => 'HTTP/1.1',
        ];
        if ($remoteAddress !== null) {
          $this->server['remote_addr'] = $remoteAddress;
        }
        $this->get = $query;
        $this->cookie = $cookies;
        if ($rawBody !== '') {
          $this->header['content-type'] = 'application/json';
        }
      }

      public function rawContent(): string
      {
        return $this->rawBody;
      }
    };
  }

  private function createFakeOpenSwooleResponse(): object
  {
    return new class {
      public ?int $status = null;
      /** @var array<string, string> */
      public array $headers = [];
      public string $body = '';
      public bool $writable = true;

      public function isWritable(): bool
      {
        return $this->writable;
      }

      public function status(int $status): void
      {
        $this->status = $status;
      }

      public function header(string $name, string $value): void
      {
        $this->headers[$name] = $value;
      }

      public function end(string $body): void
      {
        $this->body = $body;
        $this->writable = false;
      }
    };
  }

  private function createFakeOpenSwooleFactory(OpenSwooleHttpServerInterface $server): OpenSwooleServerFactoryInterface
  {
    return new class($server) implements OpenSwooleServerFactoryInterface {
      public function __construct(
        private readonly OpenSwooleHttpServerInterface $server,
      )
      {
      }

      public function create(string $host, int $port): OpenSwooleHttpServerInterface
      {
        return $this->server;
      }
    };
  }

  /**
   * @param class-string $className
   * @return void
   * @throws \ReflectionException
   */
  private function resetSingleton(string $className): void
  {
    $instanceProperty = new ReflectionProperty($className, 'instance');
    $instanceProperty->setValue(null, null);
  }

  /**
   * @param object $instance
   * @param string $propertyName
   * @return mixed
   * @throws \ReflectionException
   */
  private function readProtectedProperty(object $instance, string $propertyName): mixed
  {
    $property = new ReflectionProperty($instance, $propertyName);
    return $property->getValue($instance);
  }
}
