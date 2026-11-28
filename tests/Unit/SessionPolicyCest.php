<?php

declare(strict_types=1);

namespace Unit;

use Assegai\Core\ApplicationPaths;
use Assegai\Core\Config\ApplicationConfigLoader;
use Assegai\Core\Exceptions\ConfigurationException;
use Assegai\Core\Http\Sessions\IsolatedSessionDirectory;
use Assegai\Core\Http\Sessions\SessionPolicy;
use Tests\Support\UnitTester;

final class SessionPolicyCest
{
  public function testSelectsAnExactHostAndPreservesTheApplicationDefault(UnitTester $I): void
  {
    $config = [
      'name' => 'PublicSession',
      'cookieSameSite' => 'Strict',
      'hosts' => [
        'admin.example.test' => ['name' => 'AdminSession', 'namespace' => 'admin'],
        'api.example.test' => ['enabled' => false],
      ],
    ];
    $public = SessionPolicy::resolve($config, 'public.example.test', 'PublicSession');
    $admin = SessionPolicy::resolve($config, 'admin.example.test', 'PublicSession');
    $api = SessionPolicy::resolve($config, 'api.example.test', 'PublicSession');

    $I->assertTrue($public->isEnabled());
    $I->assertNull($public->namespace);
    $I->assertSame('Strict', $public->options['cookieSameSite']);
    $I->assertSame('admin', $admin->namespace);
    $I->assertSame('AdminSession', $admin->options['name']);
    $I->assertFalse($api->isEnabled());
    $I->assertNull(SessionPolicy::resolve($config, 'not-admin.example.test', 'PublicSession')->namespace);
    $I->assertFalse(SessionPolicy::resolve(['enabled' => false], 'admin.example.test', 'PHPSESSID')->isEnabled());
  }

  public function testRejectsInvalidOrSharedIsolationSettings(UnitTester $I): void
  {
    $admin = ['name' => 'AdminSession', 'namespace' => 'admin'];
    foreach ([
      ['*.example.test' => $admin],
      ['admin.example.test:443' => $admin],
      ['admin.example.test' => $admin + ['cookieDomain' => '.example.test']],
      ['admin.example.test' => array_replace($admin, ['name' => 'publicsession'])],
      ['admin.example.test' => array_replace($admin, ['namespace' => '../admin'])],
      ['admin.example.test' => $admin, 'second.example.test' => array_replace($admin, ['name' => 'SecondSession'])],
      array_fill_keys(array_map(static fn(int $i): string => "host$i.example.test", range(1, 65)), ['enabled' => false]),
    ] as $hosts) {
      $I->expectThrowable(ConfigurationException::class, static function () use ($hosts): void {
        SessionPolicy::resolve(['hosts' => $hosts], 'public.example.test', 'PublicSession');
      });
    }
  }

  public function testIsolatedFilesRequireDedicatedStateAndRejectCustomHandlers(UnitTester $I): void
  {
    $root = sys_get_temp_dir() . '/assegai-session-policy-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    mkdir($root . '/app', 0700);
    mkdir($root . '/state', 0700);
    $previousHandler = session_module_name();
    try {
      $implicit = new ApplicationPaths($root . '/app', environmentFile: null);
      $I->expectThrowable(ConfigurationException::class, static fn() => IsolatedSessionDirectory::resolve($implicit, 'admin'));

      $paths = new ApplicationPaths($root . '/app', stateDirectory: $root . '/state', environmentFile: null);
      $store = IsolatedSessionDirectory::resolve($paths, 'admin');
      $I->assertSame(realpath($root) . '/state/sessions/host-admin', $store);
      $I->assertSame(0700, fileperms($store) & 0777);

      session_set_save_handler(new \SessionHandler());
      $I->assertSame('user', session_module_name());
      $I->expectThrowable(ConfigurationException::class, static fn() => IsolatedSessionDirectory::resolve($paths, 'admin'));
    } finally {
      session_module_name($previousHandler);
      foreach (['/state/sessions/host-admin', '/state/sessions', '/state', '/app', ''] as $path) {
        if (is_dir($root . $path)) {
          rmdir($root . $path);
        }
      }
    }
  }

  public function testConfigurationFragmentsCannotOverwriteTheSessionAccumulator(UnitTester $I): void
  {
    $root = sys_get_temp_dir() . '/assegai-session-config-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    mkdir($root . '/config', 0700);
    file_put_contents($root . '/config/auth.php', '<?php return ["session" => ["enabled" => false]];');
    file_put_contents($root . '/config/secure.php', '<?php $config = ["databases" => []]; return $config;');
    try {
      $I->assertSame(
        ['session' => ['enabled' => false], 'databases' => []],
        ApplicationConfigLoader::load($root),
      );
    } finally {
      unlink($root . '/config/secure.php');
      unlink($root . '/config/auth.php');
      rmdir($root . '/config');
      rmdir($root);
    }
  }
}
