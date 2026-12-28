<?php

namespace Unit;

use Assegai\Core\AssegaiFactory;
use Assegai\Core\ApiDocs\OpenApiGenerator;
use Assegai\Core\ApiDocs\PostmanCollectionGenerator;
use Assegai\Core\ApiDocs\SwaggerUiRenderer;
use Assegai\Core\ApiDocs\TypeScriptClientGenerator;
use Assegai\Core\Config\ComposerConfig;
use Assegai\Core\Config\ProjectConfig;
use Assegai\Core\Consumers\MiddlewareConsumer;
use Assegai\Core\ControllerManager;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Responses\Interfaces\ResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Http\Responses\Responders\JsonResponder;
use Assegai\Core\Http\Responses\Responders\Responder;
use Assegai\Core\ModuleManager;
use Mocks\ApiDocsAppModule;
use Mocks\ApiDocsInheritedHostAppModule;
use Mocks\ApiDocsSharedMountedAppModule;
use Mocks\ApiDocsSharedHostMountedAppModule;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\UnitTester;

class ApiDocsCest
{
  private string $workspace = '';
  private string $originalWorkingDirectory = '';
  private string $envFile = '';
  private string $configDirectory = '';
  private string $defaultConfigFile = '';
  private string $sourceDirectory = '';
  private string $logsDirectory = '';
  private string $logFile = '';

  public function _before(UnitTester $I): void
  {
    $this->originalWorkingDirectory = getcwd() ?: '.';
    $this->workspace = sys_get_temp_dir() . '/assegai-api-docs-' . uniqid('', true);
    $this->envFile = $this->workspace . '/.env';
    $this->configDirectory = $this->workspace . '/config';
    $this->defaultConfigFile = $this->configDirectory . '/default.php';
    $this->sourceDirectory = $this->workspace . '/src';
    $this->logsDirectory = $this->workspace . '/logs';
    $this->logFile = $this->logsDirectory . '/assegai.log';
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
    require_once dirname(__DIR__) . '/Mocks/MockApiDocs.php';
    mkdir($this->workspace, 0777, true);
    mkdir($this->configDirectory, 0777, true);
    mkdir($this->sourceDirectory, 0777, true);
    file_put_contents($this->workspace . '/composer.json', json_encode([
      'name' => 'tests/api-docs-app',
      'version' => '0.1.0',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    file_put_contents($this->workspace . '/assegai.json', json_encode([
      'name' => 'Test API',
      'apiDocs' => [
        'enabled' => true,
      ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    file_put_contents($this->envFile, '');
    file_put_contents($this->defaultConfigFile, '<?php return [];');
    chdir($this->workspace);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_SCHEME'] = 'http';
    $_SERVER['HTTP_HOST'] = 'localhost:5050';
    $_SERVER['REQUEST_URI'] = '/docs';
    $_GET['path'] = 'docs';
    putenv('ASSEGAI_WORKING_DIR');

    $this->resetRequestSingleton();
  }

  public function _after(UnitTester $I): void
  {
    $this->resetRequestSingleton();
    putenv('ASSEGAI_WORKING_DIR');
    chdir($this->originalWorkingDirectory);

    if (is_file($this->workspace . '/composer.json')) {
      unlink($this->workspace . '/composer.json');
    }

    if (is_file($this->workspace . '/assegai.json')) {
      unlink($this->workspace . '/assegai.json');
    }

    if (is_file($this->envFile)) {
      unlink($this->envFile);
    }

    if (is_file($this->defaultConfigFile)) {
      unlink($this->defaultConfigFile);
    }

    if (is_file($this->logFile)) {
      unlink($this->logFile);
    }

    if (is_dir($this->logsDirectory)) {
      rmdir($this->logsDirectory);
    }

    if (is_dir($this->sourceDirectory)) {
      rmdir($this->sourceDirectory);
    }

    if (is_dir($this->configDirectory)) {
      rmdir($this->configDirectory);
    }

    if (is_dir($this->workspace)) {
      rmdir($this->workspace);
    }
  }

  public function testOpenApiGenerationIncludesDtoSchemasAndValidation(UnitTester $I): void
  {
    $generator = new OpenApiGenerator(
      ControllerManager::getInstance(),
      ModuleManager::getInstance(),
      Request::getInstance(),
      new ComposerConfig(),
      new ProjectConfig(),
    );

    $document = $generator->generate(ApiDocsAppModule::class);

    $I->assertSame('3.1.0', $document['openapi']);
    $I->assertArrayHasKey('/posts', $document['paths']);
    $I->assertArrayHasKey('post', $document['paths']['/posts']);
    $I->assertArrayHasKey('requestBody', $document['paths']['/posts']['post']);
    $I->assertSame(
      ['application/json', 'application/x-www-form-urlencoded', 'multipart/form-data'],
      array_keys($document['paths']['/posts']['post']['requestBody']['content'])
    );
    $I->assertSame(201, (int) array_key_first($document['paths']['/posts']['post']['responses']));
    $I->assertArrayHasKey('/posts/{id}', $document['paths']);
    $I->assertSame('integer', $document['paths']['/posts/{id}']['get']['parameters'][0]['schema']['type']);
    $I->assertSame('search', $document['paths']['/posts']['get']['parameters'][0]['name']);
    $I->assertSame('page', $document['paths']['/posts']['get']['parameters'][1]['name']);
    $I->assertSame('string', $document['components']['schemas']['CreatePostDTO']['properties']['title']['type']);
    $I->assertSame(1, $document['components']['schemas']['CreatePostDTO']['properties']['title']['minLength']);
    $I->assertContains('string', $document['components']['schemas']['CreatePostDTO']['properties']['title']['x-assegai-validation']);
    $I->assertSame(['title', 'body'], $document['components']['schemas']['CreatePostDTO']['required']);
    $I->assertArrayHasKey('/pages/home', $document['paths']);
    $I->assertSame(
      'text/html',
      array_key_first($document['paths']['/pages/home']['get']['responses']['200']['content'])
    );
    $I->assertSame(
      'Rendered HTML response.',
      $document['paths']['/pages/home']['get']['responses']['200']['content']['text/html']['schema']['description']
    );
    $I->assertArrayHasKey('/nodes/{id}', $document['paths']);
    $I->assertSame(
      '#/components/schemas/RecursiveNodeDTO',
      $document['paths']['/nodes/{id}']['get']['responses']['200']['content']['application/json']['schema']['$ref']
    );
    $I->assertSame(
      '#/components/schemas/RecursiveNodeDTO',
      $document['components']['schemas']['RecursiveNodeDTO']['properties']['next']['$ref']
    );
    $I->assertTrue($document['components']['schemas']['RecursiveNodeDTO']['properties']['next']['nullable']);
    $I->assertArrayNotHasKey('View', $document['components']['schemas'] ?? []);
  }

  public function testConstrainedHostPatternsRenderValidOpenApiServerUrls(UnitTester $I): void
  {
    $this->resetSingleton(ModuleManager::class);
    $this->resetSingleton(ControllerManager::class);
    $this->resetRequestSingleton();

    $generator = new OpenApiGenerator(
      ControllerManager::getInstance(),
      ModuleManager::getInstance(),
      Request::getInstance(),
      new ComposerConfig(),
      new ProjectConfig(),
    );

    $document = $generator->generate(ApiDocsAppModule::class);
    $servers = $document['paths']['/runtime/status']['get']['servers'] ?? [];
    $legacyServers = $document['paths']['/legacy-host/status']['get']['servers'] ?? [];
    $portServers = $document['paths']['/port-host/status']['get']['servers'] ?? [];

    $I->assertSame('http://{vendor_runtime_slug}.runtime.localhost', $servers[0]['url'] ?? null);
    $I->assertArrayHasKey('vendor_runtime_slug', $servers[0]['variables'] ?? []);
    $I->assertSame('vendor_runtime_slug', $servers[0]['variables']['vendor_runtime_slug']['default'] ?? null);
    $I->assertSame('http://{tenant-id}.example.com', $legacyServers[0]['url'] ?? null);
    $I->assertArrayHasKey('tenant-id', $legacyServers[0]['variables'] ?? []);
    $I->assertSame('tenant-id', $legacyServers[0]['variables']['tenant-id']['default'] ?? null);
    $I->assertSame('http://{tenant}:8080', $portServers[0]['url'] ?? null);
    $I->assertSame('http://api.{tenant}:8080', $portServers[1]['url'] ?? null);
    $I->assertSame('http://api.{tenant}:8081', $portServers[2]['url'] ?? null);
    $I->assertArrayHasKey('tenant', $portServers[0]['variables'] ?? []);
    $I->assertSame('tenant', $portServers[0]['variables']['tenant']['default'] ?? null);
  }

  public function testOpenApiGenerationIncludesInheritedHostServers(UnitTester $I): void
  {
    $this->resetSingleton(ModuleManager::class);
    $this->resetSingleton(ControllerManager::class);
    $this->resetRequestSingleton();

    $generator = new OpenApiGenerator(
      ControllerManager::getInstance(),
      ModuleManager::getInstance(),
      Request::getInstance(),
      new ComposerConfig(),
      new ProjectConfig(),
    );

    $document = $generator->generate(ApiDocsInheritedHostAppModule::class);
    $servers = $document['paths']['/console/child/status']['get']['servers'] ?? [];

    $I->assertSame('http://{tenant}.console.example.com', $servers[0]['url'] ?? null);
    $I->assertArrayHasKey('tenant', $servers[0]['variables'] ?? []);
    $I->assertSame('tenant', $servers[0]['variables']['tenant']['default'] ?? null);
  }

  public function testOpenApiGenerationIncludesEverySharedModuleMount(UnitTester $I): void
  {
    $this->resetSingleton(ModuleManager::class);
    $this->resetSingleton(ControllerManager::class);
    $this->resetRequestSingleton();

    $generator = new OpenApiGenerator(
      ControllerManager::getInstance(),
      ModuleManager::getInstance(),
      Request::getInstance(),
      new ComposerConfig(),
      new ProjectConfig(),
    );

    $document = $generator->generate(ApiDocsSharedMountedAppModule::class);
    $apiOperation = $document['paths']['/api/shared/{id}']['get'] ?? null;
    $controlOperation = $document['paths']['/control/shared/{id}']['get'] ?? null;

    $I->assertNotNull($apiOperation);
    $I->assertNotNull($controlOperation);
    $I->assertNotSame($apiOperation['operationId'], $controlOperation['operationId']);
    $I->assertSame('integer', $apiOperation['parameters'][0]['schema']['type'] ?? null);
    $I->assertSame('integer', $controlOperation['parameters'][0]['schema']['type'] ?? null);
  }

  public function testOpenApiGenerationMergesHostsForAnIdenticallyMountedSharedRoute(UnitTester $I): void
  {
    $this->resetSingleton(ModuleManager::class);
    $this->resetSingleton(ControllerManager::class);
    $this->resetRequestSingleton();

    $generator = new OpenApiGenerator(
      ControllerManager::getInstance(),
      ModuleManager::getInstance(),
      Request::getInstance(),
      new ComposerConfig(),
      new ProjectConfig(),
    );

    $document = $generator->generate(ApiDocsSharedHostMountedAppModule::class);
    $operation = $document['paths']['/gateway/shared-host']['get'] ?? null;
    $serverUrls = array_column($operation['servers'] ?? [], 'url');
    sort($serverUrls);

    $I->assertNotNull($operation);
    $I->assertSame([
      'http://api.example.com',
      'http://control.example.com',
    ], $serverUrls);
  }

  public function testSwaggerUiRendererTargetsTheGeneratedSpec(UnitTester $I): void
  {
    $renderer = new SwaggerUiRenderer();
    $html = $renderer->render('/openapi.json', 'Test API Docs');

    $I->assertStringContainsString('SwaggerUIBundle', $html);
    $I->assertStringContainsString('/openapi.json', $html);
    $I->assertStringContainsString('Test API Docs', $html);
  }

  public function testTheGeneratedOpenApiDocumentCanFeedPostmanAndTypeScriptOutputs(UnitTester $I): void
  {
    $generator = new OpenApiGenerator(
      ControllerManager::getInstance(),
      ModuleManager::getInstance(),
      Request::getInstance(),
      new ComposerConfig(),
      new ProjectConfig(),
    );

    $document = $generator->generate(ApiDocsAppModule::class);
    $postman = (new PostmanCollectionGenerator())->generate($document);
    $typescript = (new TypeScriptClientGenerator())->generate($document);

    $I->assertSame('Test API API Collection', $postman['info']['name']);
    $I->assertStringContainsString('createAssegaiClient', $typescript);
    $I->assertStringContainsString('createpostdto', strtolower($typescript));
    $I->assertStringContainsString('apiDocsPostsCreate', $typescript);
    $I->assertStringContainsString("baseUrl = 'http://localhost:5050'", $typescript);
  }

  public function testRawJsonResponsesCanEmitOpenApiDocumentsWithoutApiEnvelope(UnitTester $I): void
  {
    $response = Response::getInstance();
    $response->reset();
    $response->setRawJsonBody([
      'openapi' => '3.1.0',
      'info' => ['title' => 'Test API', 'version' => '0.1.0'],
      'paths' => [],
    ]);

    $method = new \ReflectionMethod(JsonResponder::class, 'encodePayload');
    $payload = $method->invoke(new JsonResponder(), $response->getBody());
    $decoded = json_decode($payload, true);

    $I->assertSame('3.1.0', $decoded['openapi']);
    $I->assertArrayNotHasKey('data', $decoded);
    $I->assertFalse($response->shouldWrapJsonBody());
  }

  public function testGeneratedOpenApiEndpointRespondsOnceWithoutFallingThrough(UnitTester $I): void
  {
    $_SERVER['REQUEST_URI'] = '/openapi.json';
    $_GET['path'] = 'openapi.json';

    $app = AssegaiFactory::create(ApiDocsAppModule::class);
    $capturingEmitter = new class implements ResponseEmitterInterface {
      /** @var array<int, array{body: string, response: ResponseInterface|null}> */
      public array $emissions = [];

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        $this->emissions[] = [
          'body' => $body,
          'response' => $response,
        ];
      }
    };

    $responder = Responder::resolveCurrent();
    $responder->setEmitter($capturingEmitter);

    $responderProperty = new ReflectionProperty($app, 'responder');
    $responderProperty->setValue($app, $responder);

    $refreshRequestScope = new \ReflectionMethod($app, 'refreshRequestScope');
    $refreshRequestScope->invoke($app);
    $responder->setEmitter($capturingEmitter);
    $responderProperty->setValue($app, $responder);

    $handleGeneratedApiDocsRequest = new \ReflectionMethod($app, 'handleGeneratedApiDocsRequest');
    $handled = $handleGeneratedApiDocsRequest->invoke($app);

    $I->assertTrue($handled);
    $I->assertCount(1, $capturingEmitter->emissions);
    $I->assertSame('3.1.0', json_decode($capturingEmitter->emissions[0]['body'], true)['openapi']);
  }

  public function testGeneratedApiDocsAreDisabledUnlessExplicitlyEnabled(UnitTester $I): void
  {
    file_put_contents($this->workspace . '/assegai.json', json_encode([
      'name' => 'Test API',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $_SERVER['REQUEST_URI'] = '/openapi.json';
    $_GET['path'] = 'openapi.json';

    $app = AssegaiFactory::create(ApiDocsAppModule::class);
    $refreshRequestScope = new \ReflectionMethod($app, 'refreshRequestScope');
    $refreshRequestScope->invoke($app);

    $handleGeneratedApiDocsRequest = new \ReflectionMethod($app, 'handleGeneratedApiDocsRequest');

    $I->assertFalse($handleGeneratedApiDocsRequest->invoke($app));
  }

  public function testGeneratedApiDocsRunThroughConfiguredMiddleware(UnitTester $I): void
  {
    $_SERVER['REQUEST_URI'] = '/openapi.json';
    $_GET['path'] = 'openapi.json';

    $app = AssegaiFactory::create(ApiDocsAppModule::class);
    $capturingEmitter = new class implements ResponseEmitterInterface {
      /** @var array<int, array{body: string, response: ResponseInterface|null}> */
      public array $emissions = [];

      public function emit(string $body, ?ResponseInterface $response = null): void
      {
        $this->emissions[] = [
          'body' => $body,
          'response' => $response,
        ];
      }
    };
    $responder = Responder::resolveCurrent();
    $responder->setEmitter($capturingEmitter);
    $responderProperty = new ReflectionProperty($app, 'responder');
    $responderProperty->setValue($app, $responder);

    $refreshRequestScope = new \ReflectionMethod($app, 'refreshRequestScope');
    $refreshRequestScope->invoke($app);
    $responder->setEmitter($capturingEmitter);
    $responderProperty->setValue($app, $responder);

    $consumer = new MiddlewareConsumer();
    $consumer->apply(
      static function (Request $request, Response $response, callable $next): void {
        $response->setStatus(403);
        $response->setRawJsonBody(['error' => 'forbidden']);
      }
    )->applyToRoutes('openapi.json');

    $routerProperty = new ReflectionProperty($app, 'router');
    $routerProperty->getValue($app)->setMiddlewareConsumer($consumer);

    $handleGeneratedApiDocsRequest = new \ReflectionMethod($app, 'handleGeneratedApiDocsRequest');
    $handled = $handleGeneratedApiDocsRequest->invoke($app);

    $I->assertTrue($handled);
    $I->assertCount(1, $capturingEmitter->emissions);
    $I->assertSame(['error' => 'forbidden'], json_decode($capturingEmitter->emissions[0]['body'], true));
    $I->assertSame(403, $capturingEmitter->emissions[0]['response']?->getStatus()->code);
  }

  public function testCreateFromProjectKeepsApiDocsBoundToTheExplicitWorkspace(UnitTester $I): void
  {
    chdir($this->originalWorkingDirectory);

    $app = AssegaiFactory::createFromProject(ApiDocsAppModule::class, $this->workspace);
    $document = $app->describeApi();

    $I->assertSame('Test API API', $document['info']['title']);
    $I->assertSame('0.1.0', $document['info']['version']);
  }

  private function resetRequestSingleton(): void
  {
    $reflection = new \ReflectionProperty(Request::class, 'instance');
    $reflection->setValue(null, null);
  }

  private function resetSingleton(string $className): void
  {
    $reflection = new ReflectionClass($className);

    if (!$reflection->hasProperty('instance')) {
      return;
    }

    $property = $reflection->getProperty('instance');
    $property->setValue(null, null);
  }
}
