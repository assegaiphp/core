<?php

namespace Unit;

use Assegai\Core\Development\ReloadSnapshot;
use Assegai\Core\Http\Requests\Interfaces\RequestInterface;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Requests\RuntimeRequestContext;
use Assegai\Core\Runtimes\OpenSwooleHttpRuntime;
use Assegai\Core\Interfaces\AppInterface;
use Codeception\Stub;
use ReflectionClass;
use Tests\Mocks\MockApp;
use Tests\Support\UnitTester;

class RequestCest
{
  protected ?Request $request = null;

  public function _before(): void
  {
    $this->request = $this->createRequest();
  }

  public function _after(): void
  {
    $this->resetRequestSingleton();
    $_GET = [];
    $_POST = [];
    $_FILES = [];
    $_SERVER = [];
    unset($_ENV['TRUSTED_PROXIES']);
    putenv('TRUSTED_PROXIES');
  }

  public function testTheGetInstanceMethod(UnitTester $I): void
  {
    $I->assertInstanceOf(Request::class, $this->request);
  }

  public function testRenamedReadersKeepLegacyRequestsWorking(UnitTester $I): void
  {
    $request = $this->createRequest(server: ['HTTP_X_SAMPLE' => 'fixture']);
    $I->assertSame('fixture', $request->getHeader('X-Sample'));
    $I->assertSame($request->getHeader('X-Sample'), $request->header('X-Sample'));
    $I->assertSame($request->getHeaders(), $request->allHeaders());
    $I->assertSame($request->isFresh(), $request->fresh());

    $custom = Stub::makeEmpty(RequestInterface::class, [
      'header' => static fn(string $name): string => $name === 'X-Sample' ? 'custom' : '',
    ]);
    $I->assertSame('custom', Request::readHeaderFrom($custom, 'X-Sample'));
  }

  public function testTheAppGetterAndSetter(UnitTester $I): void
  {
    $app = new MockApp();

    $I->assertNull($this->request->getApp());
    $this->request->setApp($app);
    $I->assertInstanceOf(AppInterface::class, $this->request->getApp());
  }

  public function testTheRequestCanHandleUrlEncodedFormPosts(UnitTester $I): void
  {
    $request = $this->createRequest(
      server: [
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
      ],
      post: [
        'name' => 'Shaka',
        'age' => '23',
      ],
    );

    $body = $request->getBody();

    $I->assertSame('Shaka', $body?->name);
    $I->assertSame('23', $body?->age);
    $I->assertSame([], $request->getFile());
  }

  public function testTheRequestCanHandleMultipartFormPostsWithFiles(UnitTester $I): void
  {
    $request = $this->createRequest(
      server: [
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'multipart/form-data; boundary=----AssegaiBoundary',
      ],
      post: [
        'name' => 'Shaka',
      ],
      files: [
        'avatar' => [
          'name' => 'avatar.png',
          'type' => 'image/png',
          'tmp_name' => '/tmp/avatar.png',
          'error' => 0,
          'size' => 1234,
        ],
      ],
    );

    $body = $request->getBody();
    $files = $request->getFile();

    $I->assertSame('Shaka', $body?->name);
    $I->assertIsObject($files);
    $I->assertSame('avatar.png', $files->avatar['name']);
  }

  public function testTheRequestCanHandleFileOnlyMultipartPosts(UnitTester $I): void
  {
    $request = $this->createRequest(
      server: [
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'multipart/form-data; boundary=----AssegaiBoundary',
      ],
      files: [
        'avatar' => [
          'name' => 'avatar.png',
          'type' => 'image/png',
          'tmp_name' => '/tmp/avatar.png',
          'error' => 0,
          'size' => 1234,
        ],
      ],
    );

    $body = $request->getBody();
    $files = $request->getFile();

    $I->assertInstanceOf(\stdClass::class, $body);
    $I->assertSame([], get_object_vars($body));
    $I->assertIsObject($files);
    $I->assertSame('avatar.png', $files->avatar['name']);
  }

  public function testTheRequestNormalizesForwardedHosts(UnitTester $I): void
  {
    $_ENV['TRUSTED_PROXIES'] = '127.0.0.1';
    $request = $this->createRequest(
      server: [
        'HTTP_HOST' => 'tenant.example.com:8080',
        'HTTP_X_FORWARDED_HOST' => 'Admin.Example.com:8443, proxy.internal',
        'REMOTE_ADDR' => '127.0.0.1',
      ],
    );

    $I->assertSame('admin.example.com', $request->getHostName());
    unset($_ENV['TRUSTED_PROXIES']);
  }

  public function testTheRequestIgnoresForwardedHostsFromUntrustedClients(UnitTester $I): void
  {
    unset($_ENV['TRUSTED_PROXIES']);
    $request = $this->createRequest(
      server: [
        'HTTP_HOST' => 'tenant.example.com:8080',
        'HTTP_X_FORWARDED_HOST' => 'admin.example.com',
        'REMOTE_ADDR' => '203.0.113.10',
      ],
    );

    $I->assertSame('tenant.example.com', $request->getHostName());
  }

  public function testTheRequestReadsTrustedProxiesFromTheProcessEnvironment(UnitTester $I): void
  {
    putenv('TRUSTED_PROXIES=127.0.0.1');
    $request = $this->createRequest(
      server: [
        'HTTP_HOST' => 'tenant.example.com',
        'HTTP_X_FORWARDED_HOST' => 'admin.example.com',
        'REMOTE_ADDR' => '127.0.0.1',
      ],
    );

    $I->assertSame('admin.example.com', $request->getHostName());
  }

  public function testConnectionAddressUsesOnlyValidTransportMetadata(UnitTester $I): void
  {
    $forwarded = [
      'HTTP_FORWARDED' => 'for=192.0.2.37',
      'HTTP_X_FORWARDED_FOR' => '192.0.2.37',
      'HTTP_X_REAL_IP' => '192.0.2.37',
    ];
    foreach (['127.0.0.1', '::1', '2001:db8::8'] as $address) {
      $request = $this->createRequest(server: $forwarded + ['REMOTE_ADDR' => $address]);
      $I->assertSame($address, $request->getConnectionAddress());
    }
    foreach (['127.0.0.1:443', 'unknown', ['127.0.0.1']] as $invalidAddress) {
      $request = $this->createRequest(server: $forwarded + ['REMOTE_ADDR' => $invalidAddress]);
      $I->assertNull($request->getConnectionAddress());
    }

    $missing = $this->createRequest(server: $forwarded);
    $I->assertNull($missing->getConnectionAddress());
    $I->assertSame('::1', $missing->getRemoteIp());
  }

  public function testOpenSwooleDoesNotUseTheLegacyFallbackForProxyTrust(UnitTester $I): void
  {
    $_ENV['TRUSTED_PROXIES'] = '127.0.0.1';
    $runtime = new OpenSwooleHttpRuntime();
    $createContext = new \ReflectionMethod($runtime, 'createRuntimeRequestContext');

    foreach ([[], ['remote_addr' => 'unknown'], ['remote_addr' => '127.0.0.1']] as $server) {
      $context = $createContext->invoke($runtime, (object)[
        'server' => $server,
        'header' => ['host' => 'public.example.test', 'x-forwarded-host' => 'admin.example.test'],
      ]);
      $request = Request::createFromRuntimeContext($context);
      $isLoopback = ($server['remote_addr'] ?? null) === '127.0.0.1';

      $I->assertSame($isLoopback ? '127.0.0.1' : null, $request->getConnectionAddress());
      $I->assertSame($server['remote_addr'] ?? '127.0.0.1', $request->getRemoteIp());
      $I->assertSame($isLoopback ? 'admin.example.test' : 'public.example.test', $request->getHostName());
    }
  }

  public function testTheRequestUriCannotBeOverriddenByAPathQueryParameter(UnitTester $I): void
  {
    $request = $this->createRequest(
      server: [
        'REQUEST_URI' => '/public?path=/admin',
      ],
      get: [
        'path' => '/admin',
      ],
    );

    $I->assertSame('/public', $request->getPath());
  }

  public function requestPathsAreDecodedOnceAcrossNativeRuntimeContexts(UnitTester $I): void
  {
    foreach (['/%61live?path=wrong' => '/alive', '/one+two/a%20b' => '/one+two/a b',
      '/%252e%252e/file' => '/%2e%2e/file', '/items/%23%3f' => '/items/#?'] as $uri => $expected) {
      $request = $this->createRequest(server: ['REQUEST_URI' => $uri], get: ['path' => 'wrong']);
      $I->assertSame($expected, $request->getPath());
      $I->assertSame($uri, $request->getUri());
      $context = (new \ReflectionMethod(OpenSwooleHttpRuntime::class, 'createRuntimeRequestContext'))->invoke(
        new OpenSwooleHttpRuntime(),
        (object)['server' => ['request_uri' => $uri], 'get' => ['path' => 'wrong']],
      );
      $I->assertSame($expected, Request::createFromRuntimeContext($context)->getPath());
    }
    $fallback = Request::createFromRuntimeContext(new RuntimeRequestContext(query: ['path' => '/literal%20name']));
    $I->assertSame('/literal%20name', $fallback->getPath());
    foreach (["/bad%00path", "/bad%0apath", "/bad\rpath"] as $uri) {
      $I->expectThrowable(\Assegai\Core\Exceptions\Http\BadRequestException::class,
        fn() => $this->createRequest(server: ['REQUEST_URI' => $uri]));
    }
  }

  public function testOpenSwoolePreservesVersionQueriesForManagedAssets(UnitTester $I): void
  {
    $asset = '/js/components.js';
    $hash = hash('sha256', 'export {};');
    $snapshot = new ReloadSnapshot('selected', [
      $asset => ['url' => "$asset?v=$hash", 'sha256' => $hash],
    ]);
    $runtime = new OpenSwooleHttpRuntime();
    $createContext = new \ReflectionMethod($runtime, 'createRuntimeRequestContext');

    foreach (['v=old' => false, "v=$hash" => true] as $query => $accepted) {
      $context = $createContext->invoke($runtime, (object)['server' => [
        'request_uri' => $asset,
        'query_string' => $query,
      ]]);
      $request = Request::createFromRuntimeContext($context);

      $I->assertSame($asset, $request->getPath());
      $I->assertSame("$asset?$query", $request->getUri());
      $I->assertSame($accepted, $snapshot->acceptsAssetRequest($request->getUri()));
    }
  }

  private function createRequest(
    array $server = [],
    array $get = ['path' => '/test'],
    array $post = [],
    array $files = [],
  ): Request {
    $this->resetRequestSingleton();

    $_GET = $get;
    $_POST = $post;
    $_FILES = $files;
    $_SERVER = array_merge([
      'REQUEST_URI' => '/test',
      'REQUEST_METHOD' => 'GET',
      'HTTP_HOST' => 'localhost',
      'REMOTE_HOST' => 'localhost',
    ], $server);

    return Request::getInstance();
  }

  private function resetRequestSingleton(): void
  {
    $requestReflection = new ReflectionClass(Request::class);
    $instanceProperty = $requestReflection->getProperty('instance');
    $instanceProperty->setValue(null, null);
  }
}
