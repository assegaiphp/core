# Session Authentication End to End

This guide implements a complete browser login flow with:

- application-owned user lookup
- `SessionAuthStrategy` for credential verification and session state
- a guard for protected controllers
- `UnauthorizedException` as the guard failure signal
- the configurable `LoginRedirectFilter` for browser redirects
- restoration of the originally requested URL after login

No interceptor is required. Guards run before interceptors, while exception filters handle the exception raised when a guard denies access.

## Install the auth strategy package

```bash
composer require assegaiphp/auth
```

## Configure the framework-owned session

An Assegai application starts the session before controllers and guards run. Configure non-secret authentication policy and the framework-owned session in `config/auth.php`:

```php
<?php

return [
  'authentication' => [
    'loginRedirect' => [
      'url' => '/auth/login',
      'statusCode' => 302,
      'preserveTarget' => true,
      'targetSessionKey' => 'auth.intended_url',
      'excludedPaths' => [],
    ],
  ],
  'session' => [
    'name' => 'backoffice_session',
    'cookieLifetime' => 3600,
    'cookiePath' => '/',
    'cookieDomain' => '',
    'cookieSecure' => null, // Automatically true for HTTPS requests.
    'cookieHttpOnly' => true,
    'cookieSameSite' => 'Lax',
  ],
];
```

When `SessionAuthStrategy` runs inside Assegai, it uses this already-active session. Its standalone `session_name` and `session_lifetime` options are therefore unnecessary in framework application code.

Sessions are enabled by default. For a stateless app, such as an API that uses
only bearer tokens, set `session.enabled` to `false` in `config/auth.php`:

```php
<?php

return [
  'session' => ['enabled' => false],
];
```

With this setting, Core skips PHP session startup and session cookies in both
the standard PHP and OpenSwoole runtimes. PHP's `session.auto_start` setting
and any session startup in application code are configured separately.

## Give an admin host its own session

Use `session.hosts` when one application serves an admin host and a public
site. Each enabled host gets a separate cookie name and its own session
store. The top-level settings apply to hosts outside the map.

```php
<?php

return [
  'session' => [
    'name' => 'PublicSession',
    'hosts' => [
      'admin.example.com' => [
        'name' => 'AdminSession',
        'namespace' => 'admin',
        'cookieSecure' => true,
        'cookieHttpOnly' => true,
        'cookieSameSite' => 'Lax',
      ],
      'api.example.com' => ['enabled' => false],
    ],
  ],
];
```

Use up to 64 exact, lowercase hostnames without ports or wildcards. Core
matches the same normalized hostname used for routing and honors forwarded
headers from configured trusted proxies. Keep route guards on privileged
routes.

Choose a unique cookie name and a unique namespace for each enabled host.
Namespace names contain up to 64 lowercase letters, digits, underscores or
hyphens, starting with a letter or digit. Isolated cookies are host-only.
The usual session cookie options apply. By default `Secure` follows the
request scheme, `HttpOnly` is enabled, and `SameSite` is `Lax`.

With PHP's `files` session handler, pass `ApplicationPaths` with an explicit,
existing `stateDirectory` to the app factory. Choose a private location
outside the application, runtime and web document roots. Core stores files
under `sessions/host-<namespace>` in that directory. Leave PHP
`session.auto_start` off and let Core start the session. An isolated host
fails to start its session if the selected store is unavailable or PHP uses
a custom session handler. A multi-server deployment must provide consistent
access to the same private session storage across its workers.

If you add an explicit state directory to an app that previously used PHP's
default file storage, the app's default session store moves to
`<stateDirectory>/sessions`.

## Add an authentication service

The auth package does not decide how users are stored. The application repository remains responsible for loading the user and its password hash.

```php
<?php

namespace App\Auth;

use App\Users\UsersRepository;
use Assegai\Auth\Strategies\SessionAuthStrategy;
use Assegai\Core\Attributes\Injectable;

#[Injectable]
final class AuthService
{
  public function __construct(private UsersRepository $users)
  {
  }

  public function login(string $email, string $password): ?object
  {
    $user = $this->users->findByEmail($email);

    if (!$user) {
      return null;
    }

    $strategy = new SessionAuthStrategy([
      'user' => $user,
      'username_field' => 'email',
      'password_field' => 'password',
    ]);

    if (!$strategy->authenticate([
      'email' => $email,
      'password' => $password,
    ])) {
      return null;
    }

    return $strategy->getUser();
  }

  public function isAuthenticated(): bool
  {
    return (new SessionAuthStrategy())->isAuthenticated();
  }

  public function getCurrentUser(): ?object
  {
    return (new SessionAuthStrategy())->getUser();
  }

  public function logout(): void
  {
    (new SessionAuthStrategy())->logout();
  }
}
```

The strategy rotates the session identifier on successful login and stores a clone of the user with the password field removed.

## Add the session guard

The guard only decides whether execution may continue:

```php
<?php

namespace App\Auth;

use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Interfaces\ICanActivate;
use Assegai\Core\Interfaces\IExecutionContext;

#[Injectable]
final readonly class SessionAuthGuard implements ICanActivate
{
  public function __construct(private AuthService $auth)
  {
  }

  public function canActivate(IExecutionContext $context): bool
  {
    return $this->auth->isAuthenticated();
  }
}
```

The protected controller configures the exception raised by the guard and the browser response policy separately:

```php
<?php

namespace App\Dashboard;

use App\Auth\AuthService;
use App\Auth\SessionAuthGuard;
use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\UseFilters;
use Assegai\Core\Attributes\UseGuards;
use Assegai\Core\Exceptions\Filters\LoginRedirectFilter;
use Assegai\Core\Exceptions\Http\UnauthorizedException;

#[Controller('dashboard')]
#[UseGuards(SessionAuthGuard::class, UnauthorizedException::class)]
#[UseFilters(LoginRedirectFilter::class)]
final readonly class DashboardController
{
  public function __construct(private AuthService $auth)
  {
  }

  #[Get]
  public function index(): array
  {
    return [
      'page' => 'dashboard',
      'user' => $this->auth->getCurrentUser(),
    ];
  }
}
```

`authentication.loginRedirect.url` is required in `config/auth.php`; the filter does not assume an application route. When the filter is registered by class name, Core resolves its complete policy from that file. The configured login path is automatically excluded from redirects so a mistakenly protected login route returns `401` instead of looping.

For a one-off controller policy, pass a configured `LoginRedirectFilter` instance to `UseFilters` instead. Applications may also replace the built-in filter with any implementation of `ExceptionFilterInterface` for bespoke behavior.

Only safe `GET` and `HEAD` targets are retained. Cross-origin, scheme-relative, and malformed targets are rejected.

The complete `authentication.loginRedirect` surface is:

- `url`: required relative or HTTP(S) login URL
- `statusCode`: `301`, `302`, `303`, `307`, or `308`; defaults to `302`
- `preserveTarget`: whether to remember safe requested URLs; defaults to `true`
- `targetSessionKey`: dot-delimited session key used for that URL
- `excludedPaths`: additional exact paths that must remain `401` responses

## Protect a browser branch with a shared login

On Core 0.11.7 and later, the following registration covers an admin
dashboard and every imported page on the admin host. Keep public controllers
in a separate branch. Register the authentication providers as shown below.

```php
namespace App\Admin;

use App\Auth\SessionAuthGuard;
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\Attributes\UseGuards;
use Assegai\Core\Exceptions\Http\UnauthorizedException;

final class AdminLoginRequired extends UnauthorizedException {}

#[Module(controllers: [AdminController::class], imports: [ReportsModule::class])]
#[UseGuards(SessionAuthGuard::class, AdminLoginRequired::class)]
final class AdminModule {}
```

Set `#[Controller(path: '/', host: 'admin.example.org')]` on
`AdminController`. Set `authentication.loginRedirect.url` to `/login`.
Register the filter once at startup for this specific exception so an
ordinary API `UnauthorizedException` still produces a 401.

```php
use App\Admin\AdminLoginRequired;
use Assegai\Core\Exceptions\Filters\LoginRedirectFilter;

$app->useGlobalFilters(LoginRedirectFilter::class, AdminLoginRequired::class);
```

Put both `GET /login` and `POST /login` on the admin controller. Apply
`#[SkipGuards(SessionAuthGuard::class)]` to each of those methods. A
child module needs no login endpoint. Handler and controller filters on
the selected route still take precedence over global filters.

For a compulsory password change, require a fully authenticated session in
`SessionAuthGuard`. On the password-change handlers, skip that one guard
and require a guard that checks for a valid pending session.

```php
use Assegai\Core\Attributes\SkipGuards;
use Assegai\Core\Attributes\UseGuards;

#[SkipGuards(SessionAuthGuard::class)]
#[UseGuards(PasswordChangeGuard::class)]
```

Keep logout available to the session types allowed to sign out. Rotate the
session identifier when granting full access. Verify that a pending session
cannot reach protected child pages or submit actions there. The built-in
filter remembers a safe return target in the session. A custom query-based
return flow must validate its target before redirecting.

## Add login and logout endpoints

```php
<?php

namespace App\Auth;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Post;
use Assegai\Core\Attributes\Res;
use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Exceptions\Http\UnauthorizedException;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Session;
use stdClass;

#[Controller('auth')]
final readonly class AuthController
{
  public function __construct(
    private AuthService $auth,
    private Session $session,
  )
  {
  }

  #[Post('login')]
  public function login(#[Body] stdClass $body, #[Res] Response $response): Response
  {
    $email = $body->email ?? null;
    $password = $body->password ?? null;

    if (!is_string($email) || !is_string($password)) {
      throw new BadRequestException('Email and password are required.');
    }

    if (!$this->auth->login($email, $password)) {
      throw new UnauthorizedException('The supplied credentials are invalid.');
    }

    $target = $this->safeLocalTarget(
      $this->session->pull('auth.intended_url', '/dashboard'),
    );

    // 303 converts the successful form POST into a safe GET request.
    return $response->redirect($target, 303);
  }

  #[Post('logout')]
  public function logout(#[Res] Response $response): Response
  {
    $this->auth->logout();
    return $response->redirect('/auth/login', 303);
  }

  private function safeLocalTarget(mixed $target): string
  {
    if (
      !is_string($target) ||
      !str_starts_with($target, '/') ||
      str_starts_with($target, '//') ||
      preg_match('/[\r\n]/', $target)
    ) {
      return '/dashboard';
    }

    return $target;
  }
}
```

The login page itself can be served by a separate `GET /auth/login` handler. It must remain public.

## Register providers

```php
<?php

namespace App;

use App\Auth\AuthController;
use App\Auth\AuthService;
use App\Auth\SessionAuthGuard;
use App\Dashboard\DashboardController;
use App\Users\UsersRepository;
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\Consumers\MiddlewareConsumer;
use Assegai\Core\Interfaces\AssegaiModuleInterface;

#[Module(
  controllers: [AuthController::class, DashboardController::class],
  providers: [UsersRepository::class, AuthService::class, SessionAuthGuard::class],
)]
final class AppModule implements AssegaiModuleInterface
{
  public function configure(MiddlewareConsumer $consumer): void
  {
  }
}
```

## Browser-only global registration

For an application where every protected route is a browser page, register one configured filter during bootstrap:

```php
$app->useGlobalFilters(
  new LoginRedirectFilter(new LoginRedirectFilterOptions(
    loginUrl: '/auth/login',
    targetSessionKey: 'auth.intended_url',
  )),
  UnauthorizedException::class,
);
```

For mixed browser and API applications, keep the redirect filter scoped to browser controllers. API controllers can use the same guard and `UnauthorizedException` without `LoginRedirectFilter`, preserving their normal `401` response.

## Replace the default filter

The built-in options cover the common redirect flow. An application can replace it with any exception filter for tenant routing, content negotiation, custom challenge headers, auditing, or another policy:

```php
#[Injectable]
#[OnException(UnauthorizedException::class)]
final class ApplicationAuthenticationFilter implements ExceptionFilterInterface
{
  public function catch(Throwable $throwable, ArgumentsHost $host): void
  {
    $request = $host->switchToHttp()->getRequest();
    $response = $host->switchToHttp()->getResponse();

    if (str_starts_with($request->getPath(), '/api/')) {
      $response->reset();
      $response->setStatus(401);
      $response->setRawJsonBody(['error' => 'authentication_required']);
      return;
    }

    $response->reset();
    $response->redirect('/tenant/login', 302);
  }
}
```

Pass the class to `UseFilters` or `useGlobalFilters`. Assegai resolves class-string filters through dependency injection; configured instances are also supported.

## Production checklist

- Use `password_hash()` when storing passwords and let `SessionAuthStrategy` verify the resulting hash.
- Add CSRF protection to login, logout, and all state-changing session-authenticated forms.
- Rate-limit failed login attempts.
- Serve authentication routes over HTTPS and retain `HttpOnly` cookies.
- Use `SameSite=None` only with `Secure=true` when a cross-site flow actually requires it.
- Never redirect to an unvalidated user-supplied return URL.
