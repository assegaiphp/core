<?php

declare(strict_types=1);

namespace Tests\Unit;

use Assegai\Core\App;
use Assegai\Core\ApplicationPaths;
use Assegai\Core\AssegaiFactory;
use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\Development\ReloadOptions;
use Assegai\Core\Development\ReloadSnapshot;
use Assegai\Core\Development\ReloadState;
use Assegai\Core\Development\ReloadStatePaths;
use Assegai\Core\Http\Requests\Interfaces\RequestInterface;
use Assegai\Core\Http\Requests\RuntimeRequestContext;
use Assegai\Core\Http\Responses\Interfaces\FileResponseEmitterInterface;
use Assegai\Core\Http\Responses\Interfaces\ResponseInterface;
use Assegai\Core\Interfaces\OnModuleInitInterface;
use Assegai\Core\Runtimes\RuntimeContext;
use Assegai\Core\WebComponents\WebComponentSupport;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\UnitTester;

#[Controller]
final class ReloadController
{
  #[Get('alive')]
  public function alive(RequestInterface $request): string { return $request->getPath(); }
}

#[Module(controllers: [ReloadController::class])]
final class ReloadModule implements OnModuleInitInterface
{
  public static int $starts = 0;
  public function onModuleInit(): void { self::$starts++; }
}

#[Module]
final class BrokenReloadModule implements OnModuleInitInterface
{
  public function onModuleInit(): void { throw new RuntimeException('Readiness must fail when initialization fails.'); }
}

final class ReloadEmitter implements FileResponseEmitterInterface
{
  public string $body = '';
  public ?string $file = null;
  public ?ResponseInterface $response = null;
  public function emit(string $body, ?ResponseInterface $response = null): void
  {
    $this->body = $body;
    $this->response = $response;
  }
  public function emitFile(string $filename, ?ResponseInterface $response = null): void
  {
    $this->file = $filename;
    $this->emit((string)file_get_contents($filename), $response);
  }
}

final class DevelopmentReloadCest
{
  private string $fixture;
  private string $root;
  private string $state;
  private array $environment;
  private array $server;
  private array $query;

  public function _before(): void
  {
    $this->environment = $_ENV;
    $this->server = $_SERVER;
    $this->query = $_GET;
    RuntimeContext::flush();
    $_ENV['ENV'] = 'TEST';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $this->fixture = realpath(sys_get_temp_dir()) . '/assegai-reload-' . bin2hex(random_bytes(8));
    $this->root = "$this->fixture/app";
    $this->state = "$this->fixture/state";
    foreach (['app/config', 'app/src', 'app/public/js', 'state'] as $directory) {
      mkdir("$this->fixture/$directory", 0700, true);
    }
    file_put_contents("$this->root/composer.json", '{"name":"tests/reload"}');
    file_put_contents("$this->root/assegai.json", '{}');
    file_put_contents("$this->root/config/default.php", '<?php return [];');
    file_put_contents("$this->root/public/js/assegai-components.min.js", 'export {};');
    file_put_contents("$this->root/public/js/assegai-components.min.css", 'body{}');
    file_put_contents("$this->root/public/.secret.txt", 'private');
    ReloadModule::$starts = 0;
  }

  public function _after(): void
  {
    RuntimeContext::flush();
    $_ENV = $this->environment;
    $_SERVER = $this->server;
    $_GET = $this->query;
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->fixture, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
      $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->fixture);
  }

  public function publicationIsExplicitBoundedAndExpires(UnitTester $I): void
  {
    $state = new ReloadState($this->paths(), $this->options());
    $I->assertNull($state->probe(100)['published']);
    $I->assertSame(hash('sha256', $this->root), $state->probe(100)['applicationRootId']);
    $I->assertDirectoryDoesNotExist("$this->state/reload");
    $I->assertFalse($state->recordHeartbeat(100));
    $I->assertFileDoesNotExist($this->filename());
    $state->publishSuccess(100);
    $I->assertSame('selected-one', $state->probe(100)['published']['selectionIdentity']);
    $I->assertTrue($state->recordHeartbeat(110));
    $I->assertNotNull($state->probe(139)['published']);
    $I->assertNull($state->probe(140)['published']);
    $I->assertNull($state->probe(109)['published']);
    $I->assertFalse($state->recordHeartbeat(140));
    $state->publishSuccess(150);
    $I->assertTrue($state->deactivate(151));
    $I->assertNull($state->probe(151)['published']);
    $I->assertFalse($state->recordHeartbeat(152));
    if (PHP_OS_FAMILY !== 'Windows') {
      $I->assertSame(0600, fileperms($this->filename()) & 0777);
    }
  }

  public function stateOnlyActionsDoNotLoadMissingOrLinkedApplicationSetup(UnitTester $I): void
  {
    $runtime = "$this->fixture/runtime";
    mkdir($runtime, 0700);
    unlink("$this->root/config/default.php");
    rmdir("$this->root/config");
    rmdir("$this->root/src");
    unlink("$this->root/composer.json");
    unlink("$this->root/assegai.json");
    $paths = new ReloadStatePaths($this->root, $runtime, $this->state);
    $state = new ReloadState($paths, $this->options());
    $state->publishSuccess(100);
    $I->assertTrue($state->recordHeartbeat(110));
    $I->assertSame(hash('sha256', $runtime), $state->probe(110)['applicationRootId']);
    $I->expectThrowable(InvalidArgumentException::class,
      fn() => new ApplicationPaths($this->root, configurationDirectory: "$this->root/config"));
    if (PHP_OS_FAMILY !== 'Windows') {
      mkdir("$this->fixture/linked-config", 0700);
      file_put_contents("$this->fixture/linked-config/default.php", '<?php throw new \\LogicException("Must not load config");');
      file_put_contents("$this->fixture/factory.php", '<?php throw new \\LogicException("Must not load factory");');
      symlink("$this->fixture/linked-config", "$this->root/config");
      symlink("$this->fixture/factory.php", "$this->root/app.php");
    }
    $independent = new ReloadState(new ReloadStatePaths($this->root, $runtime, $this->state), $this->options());
    $I->assertTrue($independent->deactivate(111));
    $I->assertNull($independent->probe(111)['published']);
    $I->assertFalse($independent->recordHeartbeat(112));
  }

  public function stateOnlyPathsRequireCanonicalExistingLocalDirectories(UnitTester $I): void
  {
    $arguments = ['applicationRoot' => $this->root, 'runtimeRoot' => $this->root, 'stateDirectory' => $this->state];
    file_put_contents("$this->fixture/file", 'not a directory');
    foreach (array_keys($arguments) as $key) {
      foreach (['', '.', 'relative', "$this->fixture/missing", "$this->fixture/file", "$this->state/../state",
        'https://example.com', "invalid\0path", "invalid\npath"] as $directory) {
        $I->expectThrowable(InvalidArgumentException::class,
          fn() => new ReloadStatePaths(...[...$arguments, $key => $directory]));
      }
    }
  }

  public function stateOnlyActionsRetainPublicationOwnership(UnitTester $I): void
  {
    $paths = new ReloadStatePaths($this->root, $this->root, $this->state);
    $state = new ReloadState($paths, $this->options());
    $state->publishSuccess(100);
    $before = file_get_contents($this->filename());
    $foreign = new ReloadState($paths, new ReloadOptions('foreign', 'session_1234567890', 'instance_one_123456',
      'reload/state.json', $this->options()->initial));
    $I->assertNull($foreign->probe(101)['published']);
    $I->expectThrowable(RuntimeException::class, fn() => $foreign->recordHeartbeat(101));
    $I->expectThrowable(RuntimeException::class, fn() => $foreign->deactivate(101));
    $other = new ReloadState($paths, $this->options(instance: 'instance_two_123456'));
    $I->assertFalse($other->recordHeartbeat(101));
    $I->assertFalse($other->deactivate(101));
    $I->assertSame($before, file_get_contents($this->filename()));
  }

  public function stateOnlyPathsRefuseOverlapsAndLinkedState(UnitTester $I): void
  {
    $runtime = "$this->fixture/runtime";
    mkdir("$runtime/state", 0700, true);
    foreach ([$this->root, $runtime, "$runtime/state"] as $directory) {
      $paths = new ReloadStatePaths($this->root, $runtime, $directory);
      $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadState($paths, $this->options()));
    }
    $parent = new ReloadStatePaths($this->root, $runtime, $this->fixture);
    $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadState($parent,
      new ReloadOptions('app', 'session_1234567890', 'instance_123456789', 'runtime/marker.json', new ReloadSnapshot('one'))));
    if (PHP_OS_FAMILY !== 'Windows') {
      symlink($this->state, "$this->fixture/state-alias");
      $I->expectThrowable(InvalidArgumentException::class,
        fn() => new ReloadStatePaths($this->root, $runtime, "$this->fixture/state-alias"));
      $paths = new ReloadStatePaths($this->root, $runtime, $this->state);
      symlink($runtime, "$this->state/reload");
      $I->expectThrowable(RuntimeException::class, fn() => new ReloadState($paths, $this->options()));
      unlink("$this->state/reload");
      rmdir($this->state);
      symlink($runtime, $this->state);
      $I->expectThrowable(RuntimeException::class, fn() => new ReloadState($paths, $this->options()));
    }
  }

  public function oldInstancesCannotImpersonateOrDeactivateTheirReplacement(UnitTester $I): void
  {
    $first = new ReloadState($this->paths(), $this->options());
    $second = new ReloadState($this->paths(), $this->options('selected-two', 'instance_two_123456'));
    $first->publishSuccess(100);
    $I->assertSame('selected-two', $second->probe(100)['selectionIdentity']);
    $I->assertNull($second->probe(100)['published']);
    $second->publishSuccess(101);
    $before = file_get_contents($this->filename());
    $I->assertSame('selected-one', $first->probe(101)['selectionIdentity']);
    $I->assertNull($first->probe(101)['published']);
    $I->assertFalse($first->recordHeartbeat(102));
    $I->assertFalse($first->deactivate(102));
    $I->assertSame($before, file_get_contents($this->filename()));
    $I->assertNotNull($second->probe(102)['published']);
  }

  public function readersRejectMalformedForeignStaleAndOversizedMarkers(UnitTester $I): void
  {
    $state = new ReloadState($this->paths(), $this->options());
    $state->publishSuccess(100);
    $valid = json_decode(file_get_contents($this->filename()), true);
    foreach ([['schema', 2], ['applicationId', 'other-app'], ['sessionId', 'another_session_123'],
      ['expiresAt', 200], ['updatedAt', 101], ['success', []], ['unexpected', true]] as [$key, $value]) {
      file_put_contents($this->filename(), json_encode([...$valid, $key => $value]));
      $I->assertNull($state->probe(100)['published']);
    }
    foreach (['null', '{bad', str_repeat(' ', ReloadSnapshot::MAX_BYTES + 1)] as $invalid) {
      file_put_contents($this->filename(), $invalid);
      $I->assertNull($state->probe(100)['published']);
      $I->expectThrowable(\Throwable::class, fn() => $state->publishSuccess(101));
      $I->assertSame($invalid, file_get_contents($this->filename()));
    }
    file_put_contents($this->filename(), json_encode([...$valid, 'applicationId' => 'other']));
    $I->expectThrowable(RuntimeException::class, fn() => $state->publishSuccess(101));
  }

  public function stateRequiresAnExternalExplicitContainedLocation(UnitTester $I): void
  {
    foreach ([new ApplicationPaths($this->root, environmentFile: null),
      new ApplicationPaths($this->root, stateDirectory: $this->root, environmentFile: null)] as $paths) {
      $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadState($paths, $this->options()));
    }
    $parent = new ApplicationPaths($this->root, stateDirectory: $this->fixture, environmentFile: null);
    $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadState($parent,
      new ReloadOptions('app', 'session_1234567890', 'instance_123456789', 'app/marker.json', new ReloadSnapshot('one'))));
    foreach (['../marker', '/marker', 'a//b', 'a/./b', 'C:/marker', 'a\\b', "a\0b"] as $filename) {
      $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadOptions('app', 'session_1234567890',
        'instance_123456789', $filename, new ReloadSnapshot('one')));
    }
    if (PHP_OS_FAMILY !== 'Windows') {
      symlink($this->root, "$this->state/reload");
      $I->expectThrowable(RuntimeException::class, fn() => new ReloadState($this->paths(), $this->options()));
    }
  }

  public function runtimeIdentityAndPublicResourcesUseTheSelectedRuntime(UnitTester $I): void
  {
    $runtime = "$this->fixture/runtime";
    mkdir("$runtime/public", 0700, true);
    file_put_contents("$runtime/public/asset.txt", 'emitted asset');
    file_put_contents("$this->root/public/asset.txt", 'authored asset');
    $paths = new ApplicationPaths($this->root, stateDirectory: $this->state, environmentFile: null, runtimeRoot: $runtime);
    $state = new ReloadState($paths, $options = $this->options());
    $I->assertSame(hash('sha256', $runtime), $state->probe(100)['applicationRootId']);
    $I->assertNotSame(hash('sha256', $this->root), $state->probe(100)['applicationRootId']);
    $state->publishSuccess(100);
    $I->assertNotNull($state->probe(100)['published']);
    $app = $this->app(paths: $paths)->enableDevelopmentReload($options);
    $asset = $this->request($app, '/asset.txt');
    $I->assertSame('emitted asset', $asset->body);
    $I->assertSame("$runtime/public/asset.txt", $asset->file);
    $probe = json_decode($this->request($app, $options->endpoint)->body, true);
    $I->assertSame(hash('sha256', $runtime), $probe['applicationRootId']);
    $I->assertStringNotContainsString($runtime, json_encode($probe));
  }

  public function stateMustRemainOutsideBothAuthoredAndRuntimeRoots(UnitTester $I): void
  {
    $runtime = "$this->fixture/runtime";
    mkdir("$runtime/state", 0700, true);
    mkdir("$this->root/state", 0700);
    foreach ([$this->root, "$this->root/state", $runtime, "$runtime/state"] as $directory) {
      $paths = new ApplicationPaths($this->root, stateDirectory: $directory, environmentFile: null, runtimeRoot: $runtime);
      $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadState($paths, $this->options()));
    }
    $parent = new ApplicationPaths($this->root, stateDirectory: $this->fixture, environmentFile: null, runtimeRoot: $runtime);
    $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadState($parent,
      new ReloadOptions('app', 'session_1234567890', 'instance_123456789', 'runtime/marker.json', new ReloadSnapshot('one'))));
    if (PHP_OS_FAMILY !== 'Windows') {
      symlink("$runtime/state", "$this->fixture/alias");
      $linked = new ApplicationPaths($this->root, stateDirectory: "$this->fixture/alias", environmentFile: null, runtimeRoot: $runtime);
      $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadState($linked, $this->options()));
    }
  }

  public function managedBundlesUseEmittedPublicFilesAndAuthoredConfiguration(UnitTester $I): void
  {
    $runtime = "$this->fixture/runtime";
    mkdir("$runtime/public/js", 0700, true);
    $options = $this->options();
    foreach (['js', 'css'] as $extension) {
      $filename = "/public/js/assegai-components.min.$extension";
      file_put_contents($runtime . $filename, file_get_contents($this->root . $filename));
      unlink($this->root . $filename);
    }
    file_put_contents("$runtime/assegai.json", '{"webComponents":{"enabled":false}}');
    $paths = new ApplicationPaths($this->root, stateDirectory: $this->state, environmentFile: null, runtimeRoot: $runtime);
    $app = $this->app(paths: $paths)->enableDevelopmentReload($options);
    (new \ReflectionMethod($app, 'refreshRequestScope'))->invoke($app);
    $tags = WebComponentSupport::renderRuntimeTags();
    $I->assertStringContainsString($options->initial->resolveBundleUrl('/js/assegai-components.min.js'), $tags);
    $I->assertStringContainsString('<link rel="stylesheet"', $tags);
    $I->assertStringContainsString('"selectionIdentity":"selected-one"', $tags);
  }

  public function lockedStateIsNotReplaced(UnitTester $I): void
  {
    $state = new ReloadState($this->paths(), $this->options());
    $state->publishSuccess(100);
    $before = file_get_contents($this->filename());
    $lock = fopen($this->filename() . '.lock', 'c');
    flock($lock, LOCK_EX);
    try {
      $I->expectThrowable(RuntimeException::class, fn() => $state->publishSuccess(101));
      $I->assertSame($before, file_get_contents($this->filename()));
    } finally {
      flock($lock, LOCK_UN);
      fclose($lock);
    }
  }

  public function launchOptionsRejectInvalidTokensEndpointsAndBounds(UnitTester $I): void
  {
    $base = ['applicationId' => 'app', 'sessionId' => 'session_1234567890', 'instanceId' => 'instance_123456789',
      'stateFile' => 'reload/state.json', 'initial' => new ReloadSnapshot('one')];
    foreach ([['applicationId', ''], ['applicationId', str_repeat('a', 129)], ['sessionId', 'short'],
      ['instanceId', 'spaces are invalid'], ['endpoint', '//remote'], ['endpoint', '/bad?query'],
      ['endpoint', '/%61live'], ['pollIntervalMs', 249], ['pollIntervalMs', 5001],
      ['maxAgeSeconds', 0], ['maxAgeSeconds', 61]] as [$name, $value]) {
      $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadOptions(...[...$base, $name => $value]));
    }
  }

  public function snapshotsUseCanonicalContentIdentityAndDeclaredCss(UnitTester $I): void
  {
    $bundles = $this->bundles();
    $snapshot = new ReloadSnapshot('one', $bundles);
    $I->assertSame($snapshot->bundleSetId, (new ReloadSnapshot('two', array_reverse($bundles, true)))->bundleSetId);
    $script = $snapshot->resolveBundleUrl('/js/assegai-components.min.js');
    $I->assertSame($bundles['/js/assegai-components.min.css']['url'], $snapshot->resolveStylesheetUrl($script));
    $I->assertNull((new ReloadSnapshot('one', array_slice($bundles, 0, 1, true)))->resolveStylesheetUrl($script));
    $I->assertTrue($snapshot->acceptsAssetRequest($script));
    $I->assertTrue($snapshot->acceptsAssetRequest('/js/assegai-components.min.js'));
    $I->assertFalse($snapshot->acceptsAssetRequest('/js/assegai-components.min.js?v=old'));
    foreach (['https://other.test/a.js', '//other/a.js', '/../a.js', '/%2e%2e/a.js', '/a%00.js', '/a.js?x=1'] as $source) {
      $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadSnapshot('one', [$source => reset($bundles)]));
    }
    $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadSnapshot('one', [
      '/a.js' => ['url' => '/a.js?v=wrong', 'sha256' => str_repeat('a', 64)],
    ]));
    $many = [];
    for ($i = 0; $i < 200; $i++) {
      $many["/js/$i.js"] = ['url' => "/js/$i.js?v=" . str_repeat('a', 64), 'sha256' => str_repeat('a', 64)];
    }
    $I->expectThrowable(InvalidArgumentException::class, fn() => new ReloadSnapshot('one', $many));
  }

  public function readinessProvesInitializedInstanceBeforePublication(UnitTester $I): void
  {
    $options = $this->options();
    $app = $this->app()->enableDevelopmentReload($options)->enableCors(['origin' => ['https://console.test']]);
    $sessionPath = session_save_path();
    $first = $this->request($app, $options->endpoint . '?path=wrong');
    $probe = json_decode($first->body, true);
    $I->assertSame(1, ReloadModule::$starts);
    $I->assertSame($sessionPath, session_save_path());
    $I->assertSame(PHP_SESSION_NONE, session_status());
    $I->assertSame('selected-one', $probe['selectionIdentity']);
    $I->assertSame($options->instanceId, $probe['instanceId']);
    $I->assertNull($probe['published']);
    $I->assertStringNotContainsString($this->fixture, $first->body);
    $I->assertSame('no-store', $first->response->getHeader('Cache-Control'));
    $I->assertSame('https://console.test', $first->response->getHeader('Access-Control-Allow-Origin'));
    $I->assertDirectoryDoesNotExist("$this->state/reload");
    (new ReloadState($this->paths(), $options))->publishSuccess();
    $published = $this->request($app, $options->endpoint);
    $I->assertNotNull(json_decode($published->body, true)['published']);
    $head = $this->request($app, $options->endpoint, 'HEAD');
    $I->assertSame('', $head->body);
    $I->assertSame(strlen($published->body), (int)$head->response->getHeader('Content-Length'));
    $post = $this->request($app, $options->endpoint, 'POST');
    $I->assertSame(405, $post->response->getStatusCode());
    $I->assertSame('GET, HEAD', $post->response->getHeader('Allow'));
    $broken = $this->request($this->app(BrokenReloadModule::class)->enableDevelopmentReload($options), $options->endpoint);
    $I->assertSame(500, $broken->response->getStatusCode());
    $I->assertStringNotContainsString('"published"', $broken->body);
  }

  public function managedStaticDeliveryAndEncodedRoutesShareTheHttpPipeline(UnitTester $I): void
  {
    $options = $this->options();
    $app = $this->app()->enableDevelopmentReload($options);
    $I->assertSame('/alive', $this->request($app, '/%61live?path=wrong')->body);
    $asset = $this->request($app, str_replace('/js/', '/%6as/', $options->initial->resolveBundleUrl('/js/assegai-components.min.js')));
    $I->assertSame('export {};', $asset->body);
    $I->assertSame('no-store', $asset->response->getHeader('Cache-Control'));
    $I->assertSame('nosniff', $asset->response->getHeader('X-Content-Type-Options'));
    $I->assertSame(404, $this->request($app, '/js/assegai-components.min.js?v=old')->response->getStatusCode());
    foreach (['/%2esecret.txt', '/%2e%2e/composer.json', '/js/%2e%2e/%2esecret.txt', '/%252esecret.txt'] as $uri) {
      $response = $this->request($app, $uri);
      $I->assertNull($response->file);
      $I->assertSame(404, $response->response->getStatusCode());
    }
  }

  public function renderingUsesTheInitialSnapshotAndSuppressesRemovedCss(UnitTester $I): void
  {
    $options = $this->options();
    $app = $this->app()->enableDevelopmentReload($options);
    (new \ReflectionMethod($app, 'refreshRequestScope'))->invoke($app);
    $tags = WebComponentSupport::renderRuntimeTags();
    $I->assertStringContainsString($options->initial->resolveBundleUrl('/js/assegai-components.min.js'), $tags);
    $I->assertStringContainsString('<link rel="stylesheet"', $tags);
    $I->assertStringContainsString('"selectionIdentity":"selected-one"', $tags);
    $I->assertStringContainsString('"bundleSetId":"' . $options->initial->bundleSetId . '"', $tags);
    $I->assertStringNotContainsString('reload', WebComponentSupport::renderRuntimeTags(dirname($this->root)));
    $withoutCss = $this->options(css: false);
    $app->enableDevelopmentReload($withoutCss);
    (new \ReflectionMethod($app, 'refreshRequestScope'))->invoke($app);
    $I->assertStringNotContainsString('<link rel="stylesheet"', WebComponentSupport::renderRuntimeTags());
    $I->assertFileExists("$this->root/public/js/assegai-components.min.css");
  }

  public function productionAndImplicitPathsNeverEnableTheDevelopmentEndpoint(UnitTester $I): void
  {
    $app = $this->app();
    $I->assertSame(404, $this->request($app, $this->options()->endpoint)->response->getStatusCode());
    $_ENV['ENV'] = 'PROD';
    $I->expectThrowable(InvalidArgumentException::class, fn() => $app->enableDevelopmentReload($this->options()));
    $_ENV['ENV'] = 'TEST';
    $app->enableDevelopmentReload($this->options());
    $_ENV['ENV'] = 'PROD';
    $I->assertSame(404, $this->request($app, $this->options()->endpoint)->response->getStatusCode());
  }

  public function applicationRenderingFlagsAndCustomBundlesRemainAuthoritative(UnitTester $I): void
  {
    file_put_contents("$this->root/public/js/custom.js", 'custom');
    file_put_contents("$this->root/config/default.php", '<?php return ["webComponents" => ["bundleUrl" => "/js/custom.js", "hotReload" => ["enabled" => false]]];');
    $app = $this->app()->enableDevelopmentReload($this->options());
    (new \ReflectionMethod($app, 'refreshRequestScope'))->invoke($app);
    $I->assertSame('<script type="module" src="/js/custom.js"></script>', WebComponentSupport::renderRuntimeTags());
    file_put_contents("$this->root/config/default.php", '<?php return ["webComponents" => ["enabled" => false, "hotReload" => ["enabled" => false]]];');
    $other = $this->app()->enableDevelopmentReload($this->options());
    (new \ReflectionMethod($other, 'refreshRequestScope'))->invoke($other);
    $I->assertSame('', WebComponentSupport::renderRuntimeTags());
  }

  private function paths(): ApplicationPaths
  {
    return new ApplicationPaths($this->root, stateDirectory: $this->state, environmentFile: null);
  }

  private function options(string $version = 'selected-one', string $instance = 'instance_one_123456', bool $css = true): ReloadOptions
  {
    return new ReloadOptions('app', 'session_1234567890', $instance, 'reload/state.json', new ReloadSnapshot($version, $this->bundles($css)));
  }

  private function bundles(bool $css = true): array
  {
    $bundles = [];
    foreach ($css ? ['js', 'css'] : ['js'] as $extension) {
      $source = "/js/assegai-components.min.$extension";
      $sha = hash_file('sha256', "$this->root/public$source");
      $bundles[$source] = ['url' => "$source?v=$sha", 'sha256' => $sha];
    }
    return $bundles;
  }

  private function filename(): string { return "$this->state/reload/state.json"; }

  private function app(string $module = ReloadModule::class, ?ApplicationPaths $paths = null): App
  {
    try {
      return AssegaiFactory::createFromProject($module, $this->root, paths: $paths ?? $this->paths());
    } finally {
      restore_error_handler();
      restore_exception_handler();
    }
  }

  private function request(App $app, string $uri, string $method = 'GET'): ReloadEmitter
  {
    $app->setRuntimeRequestContext(new RuntimeRequestContext(server: [
      'REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method, 'HTTP_HOST' => 'localhost',
      'HTTP_ORIGIN' => 'https://console.test',
    ], query: ['path' => 'wrong']));
    $app->setRuntimeResponseEmitter($emitter = new ReloadEmitter());
    (new \ReflectionMethod($app, 'runDefaultHttpLifecycle'))->invoke($app);
    return $emitter;
  }
}
